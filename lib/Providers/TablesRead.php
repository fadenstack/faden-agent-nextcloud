<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * Reading Tables. The person's tables are the ones Tables lists for them now ("personal"); an administrator can narrow
 * them to listed table IDs. A table gives its columns and up to 100 rows from `offset` on, fewer when they do not fit in
 * one answer (NativeList::BYTES). Only named fields leave the server: never user IDs, owners or share rights. A people
 * cell gives display names only; a link cell gives its title and address, without a user name or password.
 *
 * ASVS 5.0 V8.2.1: access is checked against Tables' own list on each read. ASVS 5.0 V15.3.1: only the fields the tool needs.
 */
final class TablesRead {
	private const ARGS = ['tableId', 'offset'];
	private const TABLE = ['id' => 'id', 'title' => 'string'];
	/** A link cell longer than this is not read. */
	private const LINK_CHARS = 10000;
	/** The most rows one answer gives. */
	public const ROWS = 100;

	public function __construct(
		private StructuredAuthority $native,
	) {
	}

	/** @return array{snapshot: array<string, mixed>, resource: array<string, mixed>} */
	public function read(array $args): array {
		if (array_diff(array_keys($args), self::ARGS) !== []) {
			throw new Problem('Use only tableId and offset.', 400);
		}
		$selection = [];
		if (array_key_exists('tableId', $args)) {
			$selection['tableId'] = ContentAuthority::argumentId($args['tableId'], 'tableId');
		}
		if (array_key_exists('offset', $args)) {
			if (!isset($selection['tableId'])) {
				throw new Problem('Ask for rows together with their tableId.', 400);
			}
			if (!is_int($args['offset']) || $args['offset'] < 0 || $args['offset'] > 1000000) {
				throw new Problem('Use an offset from 0 to 1000000.', 400);
			}
			$selection['offset'] = $args['offset'];
		}
		$policy = $this->native->policy('tables');
		$personal = in_array('personal', $policy['collections'], true);
		$inScope = static fn (array $table): bool => $personal || in_array((string)$table['id'], $policy['collections'], true);
		$tables = NativeList::entries($this->native->request($policy, 'tables', 'tables', 0));
		if (!isset($selection['tableId'])) {
			$shown = array_values(array_filter($tables, $inScope));
			$snapshot = NativeList::answer('tables', NativeList::part(NativeFields::list($shown, self::TABLE)), count($tables) - count($shown),
				'There are more tables than the 50 shown. Ask for a table by its tableId.');
			return $this->answer($policy, 'personal', $selection, $snapshot);
		}
		$id = $selection['tableId'];
		$table = array_values(array_filter($tables, static fn (array $table): bool => $table['id'] === $id))[0] ?? null;
		if ($table === null) {
			throw new Problem('This table is not among your tables. Call the tool without tableId to get the list with the IDs.', 404);
		}
		if (!$inScope($table)) {
			throw new Problem('This table is outside the configured scope.', 403);
		}
		$columns = NativeList::entries($this->native->request($policy, 'tables', 'columns', $id));
		$named = [];
		$types = [];
		$labels = [];
		foreach ($columns as $column) {
			if (($column['tableId'] ?? null) !== $id) {
				throw new Problem('Malformed native column membership.', 503);
			}
			$value = NativeFields::pick($column, ['id' => 'id', 'title' => 'string', 'type' => 'string', 'subtype' => '?string']);
			$type = $value['type'] . ($value['subtype'] === null || $value['subtype'] === '' ? '' : '-' . $value['subtype']);
			$named[] = ['id' => $value['id'], 'title' => $value['title'], 'type' => $type];
			$types[$value['id']] = $value['type'] === 'text' && $value['subtype'] === 'link' ? 'link' : $value['type'];
			if ($value['type'] === 'selection') {
				$labels[$value['id']] = array_column(NativeFields::list($column['selectionOptions'] ?? [], ['id' => 'id', 'label' => 'string']), 'label', 'id');
			}
		}
		$offset = $selection['offset'] ?? 0;
		$rows = NativeList::entries($this->native->request($policy, 'tables', 'rows', $id, offset: $offset));
		$nameless = false;
		$unknown = false;
		$values = [];
		foreach (array_slice($rows, 0, self::ROWS) as $row) {
			if (($row['tableId'] ?? null) !== $id) {
				throw new Problem('Malformed native row membership.', 503);
			}
			$cells = [];
			foreach (NativeList::entries($row['data'] ?? null, 'columnId') as $cell) {
				$column = ContentAuthority::id($cell['columnId']);
				if (!isset($types[$column]) || !array_key_exists('value', $cell)) {
					throw new Problem('Malformed native cell membership.', 503);
				}
				if ($types[$column] === 'usergroup') {
					[$value, $missing] = self::people($cell['value']);
					$nameless = $nameless || $missing;
				} elseif ($types[$column] === 'link' && is_string($cell['value'])) {
					$link = self::link($cell['value']);
					$value = $link === null ? null : ['value' => $link];
				} else {
					$value = self::cell($cell['value'], $labels[$column] ?? null);
				}
				if ($value === null) {
					$unknown = true;
					continue;
				}
				$cells[] = ['column' => $column] + $value;
			}
			$values[] = ['id' => ContentAuthority::id($row['id'] ?? null), 'cells' => $cells];
		}
		$head = ['table' => NativeFields::pick($table, self::TABLE), 'columns' => $named];
		[$shown, $cut] = self::fit($head, $values);
		$notes = [];
		if (count($rows) > count($shown)) {
			$notes[] = count($shown) === self::ROWS
				? 'The table has more rows than the 100 shown. Ask again with offset ' . ($offset + self::ROWS) . ' to go on.'
				: 'The table has more rows than the ' . count($shown) . ' shown, as more do not fit in one answer. Ask again with offset ' . ($offset + count($shown)) . ' to go on.';
		}
		if ($cut !== null) {
			$notes[] = 'Long cells in row ' . $cut . ' are cut, and end with "…".';
		}
		if ($nameless) {
			$notes[] = 'Some entries of people columns have no name, and are not shown.';
		}
		if ($unknown) {
			$notes[] = 'Some cells hold a kind of value this tool does not read, and are not shown.';
		}
		$snapshot = $head + ['rows' => $shown, 'complete' => count($rows) <= count($shown), 'withheld' => 0, 'note' => $notes ? implode(' ', $notes) : null];
		return $this->answer($policy, (string)$id, $selection, $snapshot);
	}

	/**
	 * A people cell: the display names of its people and groups, never their IDs or types. An entry without a display
	 * name is left out (the second value says so). Anything else than a list gives null, and the cell is left out.
	 *
	 * @return array{0: ?array{value: ?list<string>}, 1: bool}
	 */
	private static function people(mixed $value): array {
		if ($value === null) {
			return [['value' => null], false];
		}
		if (!is_array($value) || !array_is_list($value)) {
			return [null, false];
		}
		$names = array_values(array_filter(array_map(static fn (mixed $entry): mixed => is_array($entry) ? ($entry['displayName'] ?? null) : null, $value),
			static fn (mixed $name): bool => is_string($name) && trim($name) !== ''));
		return [['value' => $names], count($names) < count($value)];
	}

	/**
	 * A link cell, which Tables keeps as JSON text: "title (address)", or the address alone when the title is empty or the
	 * address. The user name and password leave both. Text that is not JSON stays as it is, without them; JSON of another
	 * form gives null, and the cell is left out.
	 */
	private static function link(string $value): ?string {
		// A cell this long is not read: no address is cut before it is cleaned.
		if (mb_strlen($value) > self::LINK_CHARS) {
			return null;
		}
		try {
			$link = json_decode($value, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException $error) {
			// JSON nested too deeply is not read; other text is an address.
			return $error->getCode() === JSON_ERROR_DEPTH ? null : ContentPlan::addressWithoutCredentials($value);
		}
		if (!is_array($link) || !is_string($link['value'] ?? null) || !(is_string($link['title'] ?? null) || !isset($link['title']))) {
			return null;
		}
		$address = ContentPlan::addressWithoutCredentials($link['value']);
		$title = ContentPlan::withoutCredentials(trim($link['title'] ?? ''));
		return $title === '' || $title === $address ? $address : $title . ' (' . $address . ')';
	}

	/**
	 * A cell's value: text, a number, a truth value or empty. A selection gives its option labels; Tables keeps one choice
	 * as its option ID, also in a string, and several as a list. An option without a label keeps its ID. Anything else
	 * gives null, and the cell is left out.
	 *
	 * @return ?array{value: mixed}
	 */
	private static function cell(mixed $value, ?array $labels): ?array {
		$label = static fn (mixed $option): mixed => (is_int($option) || (is_string($option) && preg_match('/^[0-9]{1,15}$/D', $option) === 1))
			&& isset($labels[(int)$option]) ? $labels[(int)$option] : $option;
		if ($labels !== null && is_array($value) && array_is_list($value) && count(array_filter($value, is_scalar(...))) === count($value)) {
			return ['value' => array_map($label, $value)];
		}
		if ($value === null || is_scalar($value)) {
			return ['value' => $labels === null ? $value : $label($value)];
		}
		return null;
	}

	/**
	 * The rows that fit in one answer, in order. A first row that does not fit alone has its longest texts cut until it
	 * does. Returns the rows and the ID of a row that was cut.
	 *
	 * @return array{0: list<array<string, mixed>>, 1: ?int}
	 */
	private static function fit(array $head, array $rows): array {
		$size = strlen(json_encode($head, JSON_THROW_ON_ERROR)) + 400;
		$shown = [];
		foreach ($rows as $row) {
			$bytes = strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
			if ($size + $bytes <= NativeList::BYTES) {
				$shown[] = $row;
				$size += $bytes;
				continue;
			}
			if ($shown === []) {
				return [[self::cut($row, NativeList::BYTES - $size)], $row['id']];
			}
			break;
		}
		return [$shown, null];
	}

	/** The row with its longest texts halved until it fits in `$room` bytes; each cut text ends with "…". */
	private static function cut(array $row, int $room): array {
		$cut = [];
		while (strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 6 * count($row['cells']) > $room) {
			$longest = null;
			$length = 1;
			foreach ($row['cells'] as $i => $cell) {
				if (is_string($cell['value']) && mb_strlen($cell['value']) > $length) {
					$longest = $i;
					$length = mb_strlen($cell['value']);
				}
			}
			if ($longest === null) {
				break;
			}
			$row['cells'][$longest]['value'] = mb_substr($row['cells'][$longest]['value'], 0, intdiv($length, 2));
			$cut[$longest] = true;
		}
		foreach (array_keys($cut) as $i) {
			$row['cells'][$i]['value'] .= '…';
		}
		return $row;
	}

	/** The answer with its source: the table (or "personal") and what was asked, so it can be read again the same way. */
	private function answer(array $policy, string $collection, array $selection, array $snapshot): array {
		if ($this->native->policy('tables')['policyVersion'] !== $policy['policyVersion']) {
			throw new Problem('The native policy changed.', 409);
		}
		$filename = json_encode($selection ?: new \stdClass(), JSON_THROW_ON_ERROR);
		return ['snapshot' => $snapshot, 'resource' => ['provider' => 'tables', 'collectionId' => $collection,
			'resourceId' => 'nextcloud:tables:' . rtrim(strtr(base64_encode($collection . "\0" . $filename), '+/', '-_'), '='),
			'revision' => StructuredProvider::digest([$policy['policyVersion'], $snapshot]), 'policyVersion' => $policy['policyVersion'],
			'sourceClass' => $policy['sourceClass'], 'audience' => 'unknown', 'filename' => $filename]];
	}
}
