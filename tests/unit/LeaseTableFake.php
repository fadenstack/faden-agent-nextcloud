<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCP\DB\Exception as DbException;

/** A database error with a chosen reason (the OCP stub's getReason() always answers null). */
final class LeaseDbError extends DbException {
	public function __construct(
		private int $why,
	) {
		parent::__construct('simulated');
	}

	public function getReason(): ?int {
		return $this->why;
	}
}

/**
 * An in-memory fdn_ai_leases table for the tests of Leases and DataErasure, with exactly the query-builder calls
 * Leases.php makes: delete / select / insert / update, where / andWhere with eq and lte, executeStatement and
 * executeQuery. It keeps the table's primary key (slot) and unique index (holder), and a rollback restores the rows.
 * It runs one request at a time: it cannot prove atomicity under real parallel requests.
 */
final class LeaseTableFake {
	/** @var list<array{slot: int, holder: string, lease: string, expires_at: int}> */
	public array $rows = [];
	/** Throw this many unique-constraint errors on the next inserts (a race lost to another request). */
	public int $uniqueClashes = 0;
	/** When set, every statement on the table throws this. */
	public ?\Throwable $failWith = null;
	public int $insertAttempts = 0;
	public int $begins = 0;
	public int $commits = 0;
	public int $rollbacks = 0;
	private bool $open = false;
	/** @var list<array{slot: int, holder: string, lease: string, expires_at: int}> */
	private array $snapshot = [];

	public function begin(): void {
		$this->begins++;
		$this->open = true;
		$this->snapshot = $this->rows;
	}

	public function commit(): void {
		$this->commits++;
		$this->open = false;
	}

	public function rollBack(): void {
		$this->rollbacks++;
		$this->rows = $this->snapshot;
		$this->open = false;
	}

	public function inTransaction(): bool {
		return $this->open;
	}

	public function query(): LeaseTableQuery {
		return new LeaseTableQuery($this);
	}

	public function holders(): array {
		return array_column($this->rows, 'holder');
	}

	public function leaseIds(): array {
		return array_column($this->rows, 'lease');
	}
}

/** One query: records what the builder calls and applies them to the table on execute. */
final class LeaseTableQuery {
	private string $kind = '';
	private array $conditions = [];
	private array $values = [];
	private array $columns = [];

	public function __construct(
		private LeaseTableFake $table,
	) {
	}

	public function expr(): self {
		return $this;
	}

	public function eq(string $column, mixed $value): array {
		return ['eq', $column, $value];
	}

	public function lte(string $column, mixed $value): array {
		return ['lte', $column, $value];
	}

	public function createNamedParameter(mixed $value, mixed $type = null): mixed {
		return $value;
	}

	public function delete(string $table): self {
		$this->kind = 'delete';
		return $this;
	}

	public function select(string ...$columns): self {
		$this->kind = 'select';
		$this->columns = $columns;
		return $this;
	}

	public function from(string $table): self {
		return $this;
	}

	public function insert(string $table): self {
		$this->kind = 'insert';
		return $this;
	}

	public function values(array $values): self {
		$this->values = $values;
		return $this;
	}

	public function update(string $table): self {
		$this->kind = 'update';
		return $this;
	}

	public function set(string $column, mixed $value): self {
		$this->values[$column] = $value;
		return $this;
	}

	public function where(array $condition): self {
		$this->conditions[] = $condition;
		return $this;
	}

	public function andWhere(array $condition): self {
		$this->conditions[] = $condition;
		return $this;
	}

	private function matches(array $row): bool {
		foreach ($this->conditions as [$op, $column, $value]) {
			if ($op === 'eq' && $row[$column] !== $value) {
				return false;
			}
			if ($op === 'lte' && !($row[$column] <= $value)) {
				return false;
			}
		}
		return true;
	}

	public function executeStatement(): int {
		if ($this->table->failWith !== null) {
			throw $this->table->failWith;
		}
		$count = 0;
		if ($this->kind === 'delete') {
			$kept = [];
			foreach ($this->table->rows as $row) {
				if ($this->matches($row)) {
					$count++;
				} else {
					$kept[] = $row;
				}
			}
			$this->table->rows = $kept;
		} elseif ($this->kind === 'update') {
			foreach ($this->table->rows as $index => $row) {
				if ($this->matches($row)) {
					$this->table->rows[$index] = array_merge($row, $this->values);
					$count++;
				}
			}
		} elseif ($this->kind === 'insert') {
			$this->table->insertAttempts++;
			if ($this->table->uniqueClashes > 0) {
				$this->table->uniqueClashes--;
				throw new LeaseDbError(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
			}
			foreach ($this->table->rows as $row) {
				if ($row['slot'] === $this->values['slot'] || $row['holder'] === $this->values['holder']) {
					throw new LeaseDbError(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
				}
			}
			$this->table->rows[] = $this->values;
			$count = 1;
		}
		return $count;
	}

	public function executeQuery(): object {
		if ($this->table->failWith !== null) {
			throw $this->table->failWith;
		}
		$rows = [];
		foreach ($this->table->rows as $row) {
			if ($this->matches($row)) {
				$rows[] = array_intersect_key($row, array_flip($this->columns));
			}
		}
		return new class($rows) {
			public function __construct(
				private array $rows,
			) {
			}

			public function fetch(): array|false {
				return array_shift($this->rows) ?? false;
			}

			public function closeCursor(): void {
			}
		};
	}
}
