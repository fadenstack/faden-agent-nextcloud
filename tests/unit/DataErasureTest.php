<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\BackgroundJob\EraseDeletedAccount;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Listener\UserDeletedListener;
use OCA\FadenstackAgent\Migration\EraseOnUninstall;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\Service\DataErasure;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\Migration\IOutput;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

// As in JournalInspectorTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface ErasureConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/** The database paths are proven on Nextcloud 31 and 35 by tests/integration/data-erasure.php. */
class DataErasureTest extends TestCase {
	private function erasure(IDBConnection $db, ?IConfig $config = null): DataErasure {
		return new DataErasure($db, new SqlJournalStore($db), new StructuredTickets($db, $this->createMock(ILockingProvider::class)),
			$config ?? $this->createMock(IConfig::class));
	}

	private function connection(bool $installed, bool $inTransaction = false): IDBConnection {
		$db = $this->getMockBuilder(ErasureConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$db->method('tableExists')->willReturn($installed);
		$db->method('inTransaction')->willReturn($inTransaction);
		return $db;
	}

	private function deleted(string $uid): UserDeletedEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return new UserDeletedEvent($user);
	}

	public function testTheDeletedUsersRowsAreFoundByTheSameOwnerKey(): void {
		$identity = new JournalIdentity('alice', hash('sha256', 'scope'), str_repeat('s', 16));
		self::assertSame($identity->ownerHash, JournalIdentity::ownerHashOf('alice'));
		self::assertNotSame($identity->ownerHash, JournalIdentity::ownerHashOf('bob'));
	}

	/** @param list<array{string, array<string, mixed>}> $warnings */
	private function logger(array &$warnings): LoggerInterface {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(static function (string|\Stringable $message, array $context = []) use (&$warnings): void {
			$warnings[] = [(string)$message, $context];
		});
		return $logger;
	}

	/** The class only, never the user id: a database error can carry it (ASVS 5.0 V16.3). */
	private static function assertOnlyTheClass(string $message, array $warnings): void {
		self::assertCount(1, $warnings);
		self::assertSame($message, $warnings[0][0]);
		self::assertSame(['app', 'class'], array_keys($warnings[0][1]));
		self::assertSame('fadenstack_agent', $warnings[0][1]['app']);
		self::assertStringNotContainsString('alice', json_encode($warnings, JSON_THROW_ON_ERROR));
	}

	private function runJob(EraseDeletedAccount $job, mixed $argument): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}

	public function testAFailedErasureNeverBlocksTheAccountDeletionAndIsTriedAgain(): void {
		// Deleting inside an open transaction: the journal refuses to nest its mutex.
		$db = $this->connection(true, true);
		$warnings = [];
		$logger = $this->logger($warnings);
		$logger->expects(self::never())->method('info');
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects(self::once())->method('add')->with(EraseDeletedAccount::class, ['owner' => JournalIdentity::ownerHashOf('alice')]);

		(new UserDeletedListener($this->erasure($db), $logger, $jobs))->handle($this->deleted('alice'));
		self::assertOnlyTheClass('Agent history of a deleted account could not be erased now ({class}); a background job tries again every hour.', $warnings);
	}

	public function testTheRetryJobFinishesTheErasureAndRemovesItself(): void {
		$argument = ['owner' => JournalIdentity::ownerHashOf('alice')];
		$jobs = $this->createMock(IJobList::class);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::never())->method('warning');
		$job = new EraseDeletedAccount($this->createMock(ITimeFactory::class), $this->erasure($this->connection(false)), $jobs, $logger);
		$jobs->expects(self::once())->method('remove')->with($job, $argument);

		$this->runJob($job, $argument);
	}

	public function testTheRetryJobStaysWhileTheErasureFails(): void {
		$warnings = [];
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects(self::never())->method('remove');
		$job = new EraseDeletedAccount($this->createMock(ITimeFactory::class), $this->erasure($this->connection(true, true)), $jobs, $this->logger($warnings));

		$this->runJob($job, ['owner' => JournalIdentity::ownerHashOf('alice')]);
		self::assertOnlyTheClass('Agent history of a deleted account could not be erased yet ({class}); the next try is in an hour.', $warnings);
	}

	public function testTheRetryJobDropsAnArgumentThatIsNoOwnerHash(): void {
		$db = $this->connection(true);
		$db->expects(self::never())->method('executeStatement');
		$jobs = $this->createMock(IJobList::class);
		$job = new EraseDeletedAccount($this->createMock(ITimeFactory::class), $this->erasure($db), $jobs, $this->createMock(LoggerInterface::class));
		$jobs->expects(self::once())->method('remove')->with($job, ['owner' => 'alice']);

		$this->runJob($job, ['owner' => 'alice']);
	}

	public function testNothingToEraseBeforeTheTablesExist(): void {
		$db = $this->connection(false);
		$db->expects(self::never())->method('executeStatement');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->with(self::anything(), self::callback(static fn (array $context): bool => $context['changes'] === 0));

		$jobs = $this->createMock(IJobList::class);
		$jobs->expects(self::never())->method('add');

		(new UserDeletedListener($this->erasure($db), $logger, $jobs))->handle($this->deleted('alice'));
	}

	public function testTheUninstallStepAlwaysErasesTheEngineCredentials(): void {
		$db = $this->connection(false);
		$config = $this->createMock(IConfig::class);
		$config->expects(self::once())->method('deleteAppFromAllUsers')->with('fadenstack_agent');
		$config->expects(self::never())->method('deleteAppValues');
		$config->expects(self::never())->method('deleteAppValue');

		(new EraseOnUninstall($this->erasure($db, $config)))->run($this->createMock(IOutput::class));
	}
}
