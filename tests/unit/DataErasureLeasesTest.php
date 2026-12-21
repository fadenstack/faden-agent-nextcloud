<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/DbalStubs.php';
require_once __DIR__ . '/LeaseTableFake.php';

use OCA\FadenstackAgent\BackgroundJob\EraseDeletedAccount;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Listener\UserDeletedListener;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\Service\DataErasure;
use OCA\FadenstackAgent\SharedAi\Leases;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

// As in DataErasureTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface DataErasureLeasesConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/**
 * Fault class: erasure of a deleted account while shared AI answers are running. GDPR Art. 17; ASVS 5.0 V14.2
 * (sensitive data in storage) and V16.5 (a failure must not break the caller). Only the lease table exists in the
 * fake database, so the journal and ticket erasure find nothing installed and stay out of the way.
 */
final class DataErasureLeasesTest extends TestCase {
	private LeaseTableFake $table;

	protected function setUp(): void {
		$this->table = new LeaseTableFake();
	}

	private function database(): IDBConnection {
		$db = $this->getMockBuilder(DataErasureLeasesConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$db->method('getQueryBuilder')->willReturnCallback(fn () => $this->table->query());
		$db->method('tableExists')->willReturnCallback(static fn (string $name): bool => $name === Leases::TABLE);
		$db->method('beginTransaction')->willReturnCallback(fn () => $this->table->begin());
		$db->method('commit')->willReturnCallback(fn () => $this->table->commit());
		$db->method('rollBack')->willReturnCallback(fn () => $this->table->rollBack());
		$db->method('inTransaction')->willReturnCallback(fn (): bool => $this->table->inTransaction());
		return $db;
	}

	private function erasure(): DataErasure {
		$db = $this->database();
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturn(1000000);
		return new DataErasure($db, new SqlJournalStore($db), new StructuredTickets($db, $this->createMock(ILockingProvider::class)),
			$this->createMock(IConfig::class), new Leases($db, $clock));
	}

	private function lease(string $uid, int $slot): void {
		$this->table->rows[] = ['slot' => $slot, 'holder' => Leases::holderOf($uid), 'lease' => 'lease-' . $uid, 'expires_at' => 1000030];
	}

	private function deleted(string $uid): UserDeletedEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return new UserDeletedEvent($user);
	}

	public function testErasingADeletedUserRemovesTheirLeaseRowsAndKeepsTheOthers(): void {
		$this->lease('alice', 0);
		$this->lease('bob', 1);
		$this->lease('carol', 2);

		$this->erasure()->forUser('bob');
		self::assertSame([Leases::holderOf('alice'), Leases::holderOf('carol')], $this->table->holders());
		self::assertSame(['lease-alice', 'lease-carol'], $this->table->leaseIds());
	}

	public function testErasingAUserWithoutALeaseChangesNothing(): void {
		$this->lease('alice', 0);
		$this->erasure()->forUser('bob');
		self::assertSame([Leases::holderOf('alice')], $this->table->holders());
	}

	public function testErasingTheAppRemovesEveryLease(): void {
		$this->lease('alice', 0);
		$this->lease('bob', 1);
		$this->erasure()->everything();
		self::assertSame([], $this->table->rows);
	}

	public function testALeaseClaimedThroughTheServiceHoldsOnlyAHashOfTheUserId(): void {
		$db = $this->database();
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturn(1000000);
		(new Leases($db, $clock))->claim('alice', 2);
		self::assertCount(1, $this->table->rows);
		self::assertStringNotContainsString('alice', json_encode($this->table->rows, JSON_THROW_ON_ERROR));
	}

	/** The rule in the code: DataErasure does not catch a failing lease erase. The listener does, and queues a retry. */
	public function testAFailingLeaseEraseStopsTheErasureAndTheListenerQueuesTheRetryByOwnerHash(): void {
		$this->lease('alice', 0);
		$this->table->failWith = new \RuntimeException('database is down for alice');

		try {
			$this->erasure()->forUser('alice');
			self::fail('The failure was swallowed inside DataErasure.');
		} catch (\RuntimeException) {
			self::assertCount(1, $this->table->rows, 'Nothing was erased.');
		}

		$warnings = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string|\Stringable $message, array $context = []) use (&$warnings): void {
			$warnings[] = [(string)$message, $context];
		});
		$logger->expects(self::never())->method('info');
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects(self::once())->method('add')->with(EraseDeletedAccount::class, ['owner' => JournalIdentity::ownerHashOf('alice')]);

		(new UserDeletedListener($this->erasure(), $logger, $jobs))->handle($this->deleted('alice'));
		self::assertCount(1, $warnings);
		self::assertSame(['app', 'class'], array_keys($warnings[0][1]));
		self::assertSame(\RuntimeException::class, $warnings[0][1]['class']);
		self::assertStringNotContainsString('alice', json_encode($warnings, JSON_THROW_ON_ERROR), 'The log holds the class, never the user id.');
	}

	/** The retry works by owner hash, which cannot give the lease holder hash: a missed lease erase is left to its 30 s expiry. */
	public function testTheRetryByOwnerHashDoesNotTouchTheLeaseTable(): void {
		$this->lease('alice', 0);
		$this->erasure()->forOwner(JournalIdentity::ownerHashOf('alice'));
		self::assertCount(1, $this->table->rows);
		self::assertSame(30, Leases::LEASE_SECONDS, 'The row lives at most this long after its last renewal.');
	}
}
