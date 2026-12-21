<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/DbalStubs.php';
require_once __DIR__ . '/LeaseTableFake.php';

use OCA\FadenstackAgent\SharedAi\Lease;
use OCA\FadenstackAgent\SharedAi\Leases;
use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

// As in DataErasureTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface LeasesTestConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/**
 * Fault class: answers at the same time under load, crashes and erasure. ASVS 5.0 V2.4 (anti-automation and limits).
 * The database is an in-memory fake that runs one request at a time (LeaseTableFake.php). It proves the rules of
 * Leases, not atomicity under real parallel requests: the primary key and the unique index of the real table do that.
 */
final class SharedAiLeasesTest extends TestCase {
	private LeaseTableFake $table;
	private int $now = 1000000;

	protected function setUp(): void {
		$this->table = new LeaseTableFake();
	}

	private function leases(): Leases {
		$db = $this->getMockBuilder(LeasesTestConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$db->method('beginTransaction')->willReturnCallback(fn () => $this->table->begin());
		$db->method('commit')->willReturnCallback(fn () => $this->table->commit());
		$db->method('rollBack')->willReturnCallback(fn () => $this->table->rollBack());
		$db->method('inTransaction')->willReturnCallback(fn (): bool => $this->table->inTransaction());
		$db->method('getQueryBuilder')->willReturnCallback(fn () => $this->table->query());
		$db->method('tableExists')->willReturn(true);
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(fn (): int => $this->now);
		return new Leases($db, $clock);
	}

	private function refusal(callable $work): RelayProblem {
		try {
			$work();
		} catch (RelayProblem $problem) {
			return $problem;
		}
		self::fail('The claim was not refused.');
	}

	public function testTheGlobalCapOfAnswersAtTheSameTimeHolds(): void {
		$leases = $this->leases();
		$slots = [];
		foreach (['u1', 'u2', 'u3'] as $uid) {
			$slots[] = $leases->claim($uid, 3)->slot;
		}
		self::assertSame([0, 1, 2], $slots);

		$problem = $this->refusal(fn () => $leases->claim('u4', 3));
		self::assertSame(RelayProblem::BUSY, $problem->reason);
		self::assertSame(429, $problem->status);
		self::assertCount(3, $this->table->rows, 'The refused person got no row.');
		self::assertNotContains(Leases::holderOf('u4'), $this->table->holders());
	}

	public function testOnePersonCannotRunTwoAnswersAtTheSameTime(): void {
		$leases = $this->leases();
		$leases->claim('u1', 5);

		$problem = $this->refusal(fn () => $leases->claim('u1', 5));
		self::assertSame(RelayProblem::BUSY_SELF, $problem->reason);
		self::assertSame(429, $problem->status);
		self::assertCount(1, $this->table->rows);
		self::assertFalse($this->table->inTransaction(), 'The refusal leaves no open transaction.');
		self::assertNotNull($leases->claim('u2', 5), 'Another person is not blocked by it.');
	}

	public function testTheOwnLeaseIsReportedBeforeTheGlobalCap(): void {
		$leases = $this->leases();
		$leases->claim('u1', 1);
		self::assertSame(RelayProblem::BUSY_SELF, $this->refusal(fn () => $leases->claim('u1', 1))->reason);
		self::assertSame(RelayProblem::BUSY, $this->refusal(fn () => $leases->claim('u2', 1))->reason);
	}

	public function testAReleasedSlotCanBeClaimedAgain(): void {
		$leases = $this->leases();
		$first = $leases->claim('u1', 1);
		self::assertSame(RelayProblem::BUSY, $this->refusal(fn () => $leases->claim('u2', 1))->reason);

		$leases->release($first);
		$second = $leases->claim('u2', 1);
		self::assertSame($first->slot, $second->slot);
		self::assertNotSame($first->id, $second->id);
		self::assertSame([Leases::holderOf('u2')], $this->table->holders());
	}

	public function testAnExpiredLeaseIsPurgedAndItsSlotReused(): void {
		$leases = $this->leases();
		$old = $leases->claim('u1', 1);

		$this->now += Leases::LEASE_SECONDS - 1;
		self::assertSame(RelayProblem::BUSY, $this->refusal(fn () => $leases->claim('u2', 1))->reason, 'One second before it runs out, the slot is still taken.');

		$this->now += 1;
		$new = $leases->claim('u2', 1);
		self::assertSame($old->slot, $new->slot);
		self::assertSame([$new->id], $this->table->leaseIds(), 'The expired row is gone.');
		self::assertSame([Leases::holderOf('u2')], $this->table->holders());
	}

	public function testAnExpiredLeaseOfTheSamePersonDoesNotBlockThem(): void {
		$leases = $this->leases();
		$leases->claim('u1', 2);
		$this->now += Leases::LEASE_SECONDS;
		$again = $leases->claim('u1', 2);
		self::assertSame(0, $again->slot);
		self::assertCount(1, $this->table->rows);
	}

	public function testAUniqueConstraintClashOnClaimIsRetriedUpToTheFourthAttempt(): void {
		$this->table->uniqueClashes = 3;
		$lease = $this->leases()->claim('u1', 2);

		self::assertSame(4, $this->table->insertAttempts);
		self::assertSame(3, $this->table->rollbacks, 'Each lost race rolls its transaction back.');
		self::assertSame([$lease->id], $this->table->leaseIds());
	}

	public function testAUniqueConstraintClashThatKeepsComingIsReportedBusy(): void {
		$this->table->uniqueClashes = 99;
		$problem = $this->refusal(fn () => $this->leases()->claim('u1', 2));

		self::assertSame(RelayProblem::BUSY, $problem->reason);
		self::assertSame(429, $problem->status);
		self::assertSame(4, $this->table->insertAttempts, 'Four attempts, no more.');
		self::assertSame(4, $this->table->rollbacks);
		self::assertSame([], $this->table->rows);
		self::assertFalse($this->table->inTransaction());
	}

	public function testADatabaseErrorThatIsNoClashIsReportedBusyWithoutARetry(): void {
		$this->table->failWith = new LeaseDbError(DbException::REASON_DEADLOCK);
		$problem = $this->refusal(fn () => $this->leases()->claim('u1', 2));

		self::assertSame(RelayProblem::BUSY, $problem->reason);
		self::assertSame(1, $this->table->begins);
		self::assertSame(1, $this->table->rollbacks);
		self::assertFalse($this->table->inTransaction());
	}

	public function testRenewReturnsFalseAfterTheLeaseWasErased(): void {
		$leases = $this->leases();
		$lease = $leases->claim('u1', 2);

		$this->now += Leases::RENEW_SECONDS;
		self::assertTrue($leases->renew($lease), 'A live lease renews.');
		self::assertSame($this->now + Leases::LEASE_SECONDS, $this->table->rows[0]['expires_at']);

		self::assertSame(1, $leases->erase('u1'));
		$this->now += Leases::RENEW_SECONDS;
		self::assertFalse($leases->renew($lease), 'An erased lease does not come back.');
		self::assertSame([], $this->table->rows, 'Renewing never recreates the row.');
	}

	public function testRenewDoesNotAskTheDatabaseBeforeRenewSecondsHavePassed(): void {
		$leases = $this->leases();
		$lease = $leases->claim('u1', 2);
		$leases->erase('u1');

		$this->now += Leases::RENEW_SECONDS - 1;
		self::assertTrue($leases->renew($lease), 'Within RENEW_SECONDS the answer is true without a query; the next renewal finds the loss.');
		$this->now += 1;
		self::assertFalse($leases->renew($lease));
	}

	public function testRenewReturnsFalseForALeaseThatRanOutAndWasTakenOver(): void {
		$leases = $this->leases();
		$old = $leases->claim('u1', 1);
		$this->now += Leases::LEASE_SECONDS;
		$leases->claim('u2', 1);

		self::assertFalse($leases->renew($old), 'The slot is the same; the lease id is not.');
	}

	public function testReleaseRemovesOnlyTheCallersOwnLease(): void {
		$leases = $this->leases();
		$a = $leases->claim('u1', 3);
		$b = $leases->claim('u2', 3);

		$leases->release($a);
		self::assertSame([$b->id], $this->table->leaseIds());
		self::assertSame([Leases::holderOf('u2')], $this->table->holders());
	}

	public function testReleasingAStaleLeaseLeavesTheNewHolderOfTheSameSlot(): void {
		$leases = $this->leases();
		$old = $leases->claim('u1', 1);
		$this->now += Leases::LEASE_SECONDS;
		$new = $leases->claim('u2', 1);
		self::assertSame($old->slot, $new->slot);

		$leases->release($old);
		self::assertSame([$new->id], $this->table->leaseIds(), 'The slot number alone does not select the row.');
		$leases->release(new Lease($new->slot, 'not-a-lease-id', $this->now));
		self::assertCount(1, $this->table->rows);
	}
}
