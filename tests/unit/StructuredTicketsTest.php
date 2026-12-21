<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/DbalStubs.php';

use OCA\FadenstackAgent\BackgroundJob\ExpireProviderTickets;
use OCA\FadenstackAgent\History\JournalIdentity;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\Service\Problem;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

// As in DataErasureTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface TicketConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/**
 * Fault class: a one-time provider ticket is used twice (a replay, a double click, a retry), or is cancelled after it
 * moved on, or has expired. ASVS 5.0 V2.3 (business-logic limits: a ticket moves once per state, so an approved
 * action is dispatched once).
 *
 * The database is an in-memory fake of exactly the query-builder calls StructuredTickets makes. It applies the WHERE
 * conditions and returns the affected-row count, so these tests prove the code's logic on the count. They cannot
 * prove atomicity under real parallel requests: that rests on the database executing the single
 * "UPDATE ... WHERE ticket_id = ? AND owner_hash = ? AND session_hash = ? AND expires_at > now AND state IN (from)"
 * statement atomically, and on the primary key of ticket_id for start().
 */
final class StructuredTicketsTest extends TestCase {
	/** @var array<string, array<string, mixed>> ticket id => row */
	private array $rows = [];
	/** @var list<string> every statement kind the fake ran, in order */
	private array $statements = [];

	private function identity(string $user = 'alice', string $session = 'session-binding-one'): JournalIdentity {
		return new JournalIdentity($user, hash('sha256', 'scope-' . $user), $session);
	}

	private static function id(string $letter): string {
		return str_repeat($letter, 48);
	}

	private function tickets(): StructuredTickets {
		$this->rows = [];
		$this->statements = [];
		$db = $this->getMockBuilder(TicketConnection::class)->getMock();
		$db->method('getQueryBuilder')->willReturnCallback(fn () => $this->builder());
		return new StructuredTickets($db, $this->createMock(ILockingProvider::class));
	}

	/** One row added by hand, for states and expiry the code itself would not create. */
	private function seed(string $id, JournalIdentity $who, string $state, int $expiresAt): void {
		$this->rows[$id] = ['ticket_id' => $id, 'owner_hash' => $who->ownerHash, 'session_hash' => $who->sessionHash, 'state' => $state, 'expires_at' => $expiresAt];
	}

	private function states(): array {
		return array_map(static fn (array $row): string => $row['state'], $this->rows);
	}

	private function builder(): IQueryBuilder {
		$expr = $this->createMock(IExpressionBuilder::class);
		foreach (['eq', 'gt', 'lte', 'in'] as $op) {
			$expr->method($op)->willReturnCallback(static fn ($column, $value): string => json_encode([$op, $column, $value], JSON_THROW_ON_ERROR));
		}
		$functions = $this->createMock(IFunctionBuilder::class);
		$counter = $this->createMock(IQueryFunction::class);
		$functions->method('count')->willReturn($counter);
		$state = new \stdClass();
		$state->kind = 'select';
		$state->table = '';
		$state->where = [];
		$state->columns = [];
		$state->sets = [];
		$state->values = [];
		$state->limit = null;
		$matches = function () use ($state): array {
			return array_filter($this->rows, static function (array $row) use ($state): bool {
				foreach ($state->where as $condition) {
					[$op, $column, $value] = json_decode($condition, true, 8, JSON_THROW_ON_ERROR);
					$cell = $row[$column];
					$ok = match ($op) {
						'eq' => $cell === $value,
						'gt' => $cell > $value,
						'lte' => $cell <= $value,
						'in' => in_array($cell, $value, true),
					};
					if (!$ok) {
						return false;
					}
				}
				return true;
			});
		};
		$query = $this->createMock(IQueryBuilder::class);
		$query->method('expr')->willReturn($expr);
		$query->method('func')->willReturn($functions);
		$query->method('createNamedParameter')->willReturnArgument(0);
		$query->method('where')->willReturnCallback(function ($condition) use ($query, $state) {
			$state->where[] = $condition;
			return $query;
		});
		$query->method('andWhere')->willReturnCallback(function ($condition) use ($query, $state) {
			$state->where[] = $condition;
			return $query;
		});
		$query->method('select')->willReturnCallback(function ($column) use ($query, $state) {
			$state->kind = 'select';
			$state->columns = [$column];
			return $query;
		});
		$query->method('from')->willReturnCallback(function ($table) use ($query, $state) {
			$state->table = $table;
			return $query;
		});
		$query->method('setMaxResults')->willReturnCallback(function ($limit) use ($query, $state) {
			$state->limit = $limit;
			return $query;
		});
		$query->method('update')->willReturnCallback(function ($table) use ($query, $state) {
			[$state->kind, $state->table] = ['update', $table];
			return $query;
		});
		$query->method('set')->willReturnCallback(function ($column, $value) use ($query, $state) {
			$state->sets[$column] = $value;
			return $query;
		});
		$query->method('delete')->willReturnCallback(function ($table) use ($query, $state) {
			[$state->kind, $state->table] = ['delete', $table];
			return $query;
		});
		$query->method('insert')->willReturnCallback(function ($table) use ($query, $state) {
			[$state->kind, $state->table] = ['insert', $table];
			return $query;
		});
		$query->method('values')->willReturnCallback(function (array $values) use ($query, $state) {
			$state->values = $values;
			return $query;
		});
		$query->method('executeQuery')->willReturnCallback(function () use ($state, $matches, $counter) {
			self::assertSame('fdn_provider_tickets', $state->table);
			$rows = array_values($matches());
			if ($state->columns === [$counter]) {
				$result = [count($rows)];
			} else {
				$result = array_map(static fn (array $row) => $row[$state->columns[0]], $rows);
				$result = $state->limit === null ? $result : array_slice($result, 0, $state->limit);
			}
			$answer = $this->createMock(IResult::class);
			$answer->method('fetchOne')->willReturn($result[0] ?? false);
			$answer->method('fetchFirstColumn')->willReturn($result);
			return $answer;
		});
		$query->method('executeStatement')->willReturnCallback(function () use ($state, $matches): int {
			self::assertSame('fdn_provider_tickets', $state->table);
			$this->statements[] = $state->kind;
			if ($state->kind === 'insert') {
				$id = $state->values['ticket_id'];
				if (isset($this->rows[$id])) {
					throw new \RuntimeException('duplicate key');
				}
				$this->rows[$id] = $state->values;
				return 1;
			}
			$hit = $matches();
			foreach ($hit as $id => $row) {
				if ($state->kind === 'delete') {
					unset($this->rows[$id]);
				} else {
					$this->rows[$id] = [...$row, ...$state->sets];
				}
			}
			return count($hit);
		});
		return $query;
	}

	public function testATicketStartedOnceMovesToItsNextStateOnce(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		self::assertSame('preparing', $tickets->state($who, self::id('a')));
		self::assertTrue($tickets->move($who, self::id('a'), ['preparing'], 'prepared'));
		self::assertSame('prepared', $tickets->state($who, self::id('a')));
	}

	public function testASecondMoveOfTheSameTicketIsRefusedAndHasNoSecondEffect(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		$effects = 0;
		// Two requests that both read "preparing" and both try the same latch, as a replayed approval would.
		foreach ([1, 2] as $request) {
			if ($tickets->move($who, self::id('a'), ['preparing'], 'prepared')) {
				$effects++;
			}
		}
		self::assertSame(1, $effects);
		self::assertSame('prepared', $tickets->state($who, self::id('a')));
	}

	public function testTheDispatchLatchLetsOnlyOneRequestDispatchAnApprovedTicket(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		foreach ([['preparing', 'prepared'], ['prepared', 'approving'], ['approving', 'approved']] as [$from, $to]) {
			self::assertTrue($tickets->move($who, self::id('a'), [$from], $to));
		}
		$dispatched = 0;
		foreach ([1, 2, 3] as $replay) {
			$dispatched += $tickets->move($who, self::id('a'), ['approved'], 'dispatching') ? 1 : 0;
		}
		self::assertSame(1, $dispatched);
		self::assertSame('dispatching', $tickets->state($who, self::id('a')));
		self::assertTrue($tickets->move($who, self::id('a'), ['dispatching'], 'finished'));
		self::assertFalse($tickets->move($who, self::id('a'), ['approved'], 'dispatching'), 'A finished ticket is not dispatched again.');
		self::assertSame('finished', $tickets->state($who, self::id('a')));
	}

	public function testAnotherUserOrSessionCannotMoveOrReadTheTicket(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		foreach ([$this->identity('bob'), $this->identity('alice', 'session-binding-two')] as $other) {
			self::assertFalse($tickets->move($other, self::id('a'), ['preparing'], 'prepared'));
			self::assertNull($tickets->state($other, self::id('a')));
		}
		self::assertSame('preparing', $tickets->state($who, self::id('a')));
	}

	public function testStartingTheSameTicketTwiceIsRefusedAsAlreadyUsed(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		$tickets->move($who, self::id('a'), ['preparing'], 'prepared');
		try {
			$tickets->start($who, self::id('a'));
			self::fail('The same ticket started twice.');
		} catch (Problem $problem) {
			self::assertSame([410, 'This native request was cancelled or already used.'], [$problem->status, $problem->getMessage()]);
		}
		self::assertSame(['prepared'], array_values($this->states()), 'The first ticket kept its state.');
	}

	public function testCancelAfterMoveWinsOnlyBeforeDispatchAndCannotUndoADispatchOrAFinish(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		$tickets->move($who, self::id('a'), ['preparing'], 'prepared');
		self::assertTrue($tickets->cancel($who, self::id('a')), 'A prepared ticket can still be cancelled.');
		self::assertFalse($tickets->move($who, self::id('a'), ['prepared'], 'approving'), 'A cancelled ticket cannot be approved.');
		self::assertTrue($tickets->cancel($who, self::id('a')), 'A second cancel is harmless.');
		self::assertSame('cancelled', $tickets->state($who, self::id('a')));

		$tickets->start($who, self::id('b'));
		foreach ([['preparing', 'prepared'], ['prepared', 'approving'], ['approving', 'approved'], ['approved', 'dispatching']] as [$from, $to]) {
			$tickets->move($who, self::id('b'), [$from], $to);
		}
		self::assertFalse($tickets->cancel($who, self::id('b')), 'cancel() refuses a ticket that is already dispatching.');
		self::assertSame('dispatching', $tickets->state($who, self::id('b')));
		$tickets->move($who, self::id('b'), ['dispatching'], 'finished');
		self::assertFalse($tickets->cancel($who, self::id('b')), 'cancel() refuses a finished ticket.');
		self::assertSame('finished', $tickets->state($who, self::id('b')));
	}

	public function testCancelBeforeStartLeavesATombstoneThatBlocksTheLateStart(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		self::assertTrue($tickets->cancel($who, self::id('c')));
		self::assertSame('cancelled', $tickets->state($who, self::id('c')));
		try {
			$tickets->start($who, self::id('c'));
			self::fail('A cancelled request was started afterwards.');
		} catch (Problem $problem) {
			self::assertSame(410, $problem->status);
		}
		self::assertFalse($tickets->move($who, self::id('c'), ['preparing'], 'prepared'));
		self::assertSame('cancelled', $tickets->state($who, self::id('c')));
	}

	public function testAnExpiredTicketCannotBeMovedCancelledOrRead(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$this->seed(self::id('d'), $who, 'approved', time() - 1);
		self::assertNull($tickets->state($who, self::id('d')));
		self::assertFalse($tickets->move($who, self::id('d'), ['approved'], 'dispatching'));
		self::assertSame(['approved'], array_values($this->states()), 'The expired row was not changed.');
	}

	public function testPruneRemovesOnlyExpiredTicketsOfEveryOwner(): void {
		$tickets = $this->tickets();
		$alice = $this->identity();
		$bob = $this->identity('bob');
		$this->seed(self::id('1'), $alice, 'finished', time() - 10);
		$this->seed(self::id('2'), $bob, 'approved', time() - 1);
		$this->seed(self::id('3'), $alice, 'approved', time() + 600);
		$this->seed(self::id('4'), $bob, 'preparing', time() + 1);
		self::assertSame(2, $tickets->prune());
		self::assertSame([self::id('3'), self::id('4')], array_keys($this->rows));
		self::assertSame(0, $tickets->prune(), 'A second prune finds nothing to remove.');
		self::assertSame(['approved', 'preparing'], array_values($this->states()));
	}

	public function testTheExpiryJobPrunesExpiredTicketsAndLeavesLiveOnes(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$this->seed(self::id('1'), $who, 'dispatching', time() - 5);
		$this->seed(self::id('2'), $who, 'prepared', time() + 600);
		$job = new ExpireProviderTickets($this->createMock(ITimeFactory::class), $tickets);
		self::assertSame(300, $job->getInterval());
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
		self::assertSame([self::id('2')], array_keys($this->rows));
		self::assertSame('prepared', $tickets->state($who, self::id('2')));
	}

	public function testStartDropsOnlyTheCallersExpiredTickets(): void {
		$tickets = $this->tickets();
		$alice = $this->identity();
		$bob = $this->identity('bob');
		$this->seed(self::id('1'), $alice, 'finished', time() - 5);
		$this->seed(self::id('2'), $bob, 'finished', time() - 5);
		$tickets->start($alice, self::id('3'));
		self::assertSame([self::id('2'), self::id('3')], array_keys($this->rows));
	}

	public function testATransitionOrIdentifierOutsideTheStateMachineIsRefusedBeforeTheDatabase(): void {
		$tickets = $this->tickets();
		$who = $this->identity();
		$tickets->start($who, self::id('a'));
		$before = count($this->statements);
		foreach ([
			[self::id('a'), ['preparing'], 'preparing'],
			[self::id('a'), ['expired'], 'prepared'],
			[self::id('a'), ['preparing'], 'unknown'],
		] as [$id, $from, $to]) {
			try {
				$tickets->move($who, $id, $from, $to);
				self::fail('An invalid transition ran.');
			} catch (Problem $problem) {
				self::assertSame(400, $problem->status);
			}
		}
		try {
			$tickets->move($who, 'not-a-ticket-id', ['preparing'], 'prepared');
			self::fail('An invalid identifier ran.');
		} catch (Problem $problem) {
			self::assertSame(400, $problem->status);
		}
		self::assertCount($before, $this->statements);
		self::assertSame(['preparing'], array_values($this->states()));
	}
}
