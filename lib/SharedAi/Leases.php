<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Answers at the same time: one lease row per running answer, at most the administrator's number for the whole Nextcloud
 * and one per person. A running answer renews its lease; a crashed one runs out after LEASE_SECONDS and frees its slot.
 * The database, because a locking cache is optional in Nextcloud. Rows hold a hash of the user id, never content.
 */
class Leases {
	public const TABLE = 'fdn_ai_leases';
	public const LEASE_SECONDS = 30;
	public const RENEW_SECONDS = 10;
	private const MAX_SLOT = 100;
	private const ATTEMPTS = 4;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $clock,
	) {
	}

	public static function holderOf(string $uid): string {
		return hash('sha256', 'fadenstack-ai-lease-v1:' . $uid);
	}

	/**
	 * Takes a free slot for the person, or refuses: busy for everyone, or this person's answer is still running. Expired
	 * leases go in the same transaction as the insert. A race on a slot or on the person retries the whole transaction.
	 *
	 * @throws RelayProblem
	 */
	public function claim(string $uid, int $parallel): Lease {
		$holder = self::holderOf($uid);
		for ($attempt = 1; ; $attempt++) {
			$lease = bin2hex(random_bytes(16));
			$this->db->beginTransaction();
			try {
				$now = $this->clock->getTime();
				$q = $this->db->getQueryBuilder();
				$q->delete(self::TABLE)->where($q->expr()->lte('expires_at', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)))->executeStatement();
				$q = $this->db->getQueryBuilder();
				$result = $q->select('slot', 'holder')->from(self::TABLE)->executeQuery();
				$used = [];
				$own = false;
				while (($row = $result->fetch()) !== false) {
					$used[(int)$row['slot']] = true;
					$own = $own || hash_equals((string)$row['holder'], $holder);
				}
				$result->closeCursor();
				if ($own) {
					$this->db->commit();
					throw new RelayProblem(RelayProblem::BUSY_SELF, 429, 'Your previous answer is still running. Wait for it, or stop it.', 5);
				}
				if (count($used) >= $parallel) {
					$this->db->commit();
					throw RelayProblem::busy($parallel);
				}
				$slot = 0;
				while (isset($used[$slot]) && $slot < self::MAX_SLOT) {
					$slot++;
				}
				$q = $this->db->getQueryBuilder();
				$q->insert(self::TABLE)->values([
					'slot' => $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT),
					'holder' => $q->createNamedParameter($holder),
					'lease' => $q->createNamedParameter($lease),
					'expires_at' => $q->createNamedParameter($now + self::LEASE_SECONDS, IQueryBuilder::PARAM_INT),
				])->executeStatement();
				$this->db->commit();
				return new Lease($slot, $lease, $now);
			} catch (RelayProblem $problem) {
				throw $problem;
			} catch (DbException $error) {
				$this->db->rollBack();
				if ($error->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION || $attempt >= self::ATTEMPTS) {
					throw RelayProblem::busy($parallel);
				}
			} catch (\Throwable) {
				if ($this->db->inTransaction()) {
					$this->db->rollBack();
				}
				throw RelayProblem::busy($parallel);
			}
		}
	}

	/** Renews the lease when RENEW_SECONDS have passed; false when the lease is gone (it ran out or was erased). */
	public function renew(Lease $lease): bool {
		$now = $this->clock->getTime();
		if ($now - $lease->renewedAt < self::RENEW_SECONDS) {
			return true;
		}
		$q = $this->db->getQueryBuilder();
		$updated = $q->update(self::TABLE)->set('expires_at', $q->createNamedParameter($now + self::LEASE_SECONDS, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('slot', $q->createNamedParameter($lease->slot, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('lease', $q->createNamedParameter($lease->id)))->executeStatement();
		$lease->renewedAt = $now;
		return $updated === 1;
	}

	public function release(Lease $lease): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('slot', $q->createNamedParameter($lease->slot, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('lease', $q->createNamedParameter($lease->id)))->executeStatement();
	}

	/** A deleted user's running lease, or every lease (the app is switched off or removed). */
	public function erase(?string $uid): int {
		if (!$this->db->tableExists(self::TABLE)) {
			return 0;
		}
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE);
		if ($uid !== null) {
			$q->where($q->expr()->eq('holder', $q->createNamedParameter(self::holderOf($uid))));
		}
		return $q->executeStatement();
	}
}
