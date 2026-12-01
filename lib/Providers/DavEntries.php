<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * Bounded list answers for Calendar, Tasks and Contacts: the date window of a calendar read, the order and the cap of
 * a list, the entries a policy withholds, and the note that tells the model what it does not see. A count never
 * refuses a read; only one oversized entry does (the providers' own 413).
 */
final class DavEntries {
	public const LIMIT = 50;
	public const PAST = 7 * 86400;
	public const AHEAD = 60 * 86400;
	public const MAX_SPAN = 400 * 86400;
	public const WITHHELD_MESSAGE = 'This entry is marked private or confidential, and the configured policy does not let the assistant read or change it.';

	/**
	 * The window of a calendar read, in Unix seconds. Without bounds: 7 days ago to 60 days ahead; with one bound, the
	 * same 67 days from it. The end comes after the start, and the window spans at most 400 days.
	 *
	 * @return array{start: int, end: int}
	 */
	public static function range(?string $start, ?string $end, int $now): array {
		$from = self::instant($start);
		$to = self::instant($end);
		if ($from === null && $to === null) {
			$from = $now - self::PAST;
			$to = $now + self::AHEAD;
		} elseif ($to === null) {
			$to = $from + self::PAST + self::AHEAD;
		} elseif ($from === null) {
			$from = $to - self::PAST - self::AHEAD;
		}
		if ($to <= $from) {
			throw new Problem('The end of the range must come after its start.', 400);
		}
		if ($to - $from > self::MAX_SPAN) {
			throw new Problem('Use a range of at most 400 days.', 400);
		}
		return ['start' => $from, 'end' => $to];
	}

	private static function instant(?string $value): ?int {
		if ($value === null || $value === '') {
			return null;
		}
		$time = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value) === 1
			? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC')) : false;
		if ($time === false || $time->format('Y-m-d\TH:i:s\Z') !== $value) {
			throw new Problem('Use start and end as UTC times like 2026-12-01T00:00:00Z.', 400);
		}
		return $time->getTimestamp();
	}

	/** RFC 4791 time-range value: 20261201T000000Z. */
	public static function caldavTime(int $time): string {
		return gmdate('Ymd\THis\Z', $time);
	}

	/** The form the tools take and answer with: 2026-12-01T00:00:00Z. */
	public static function isoTime(int $time): string {
		return gmdate('Y-m-d\TH:i:s\Z', $time);
	}

	/**
	 * The direct properties of each component of a name (a VEVENT's own lines, not its VALARM's), unfolded.
	 *
	 * @return list<list<array{name: string, header: string, value: string}>>
	 */
	public static function components(string $raw, string $component): array {
		$unfolded = preg_replace('/\r?\n[ \t]/', '', $raw) ?? '';
		$found = [];
		$stack = [];
		$current = null;
		foreach (preg_split('/\r?\n/', $unfolded) ?: [] as $line) {
			$upper = strtoupper($line);
			if (str_starts_with($upper, 'BEGIN:')) {
				$stack[] = trim(substr($upper, 6));
				if ($current === null && end($stack) === $component) {
					$current = ['depth' => count($stack), 'properties' => []];
				}
				continue;
			}
			if (str_starts_with($upper, 'END:')) {
				if ($current !== null && count($stack) === $current['depth']) {
					$found[] = $current['properties'];
					$current = null;
				}
				array_pop($stack);
				continue;
			}
			if ($current === null || count($stack) !== $current['depth']) {
				continue;
			}
			$property = self::property($line);
			if ($property !== null) {
				$current['properties'][] = $property;
			}
		}
		return $found;
	}

	/** One unfolded content line; the value separator can follow quoted parameters holding colons. */
	public static function property(string $line): ?array {
		$quoted = false;
		for ($index = 0, $length = strlen($line); $index < $length; $index++) {
			if ($line[$index] === '"') {
				$quoted = !$quoted;
			}
			if ($line[$index] !== ':' || $quoted) {
				continue;
			}
			$header = substr($line, 0, $index);
			$name = strtoupper(explode(';', $header, 2)[0]);
			$dot = strrpos($name, '.');
			return ['name' => $dot === false ? $name : substr($name, $dot + 1), 'header' => $header, 'value' => substr($line, $index + 1)];
		}
		return null;
	}

	/** The first value of a property among a component's properties. */
	private static function first(array $properties, string $name): ?array {
		foreach ($properties as $property) {
			if ($property['name'] === $name) {
				return $property;
			}
		}
		return null;
	}

	/** A DTSTART or DUE as Unix seconds: UTC, with its TZID, floating (read as UTC) or an all-day date. */
	public static function time(?array $property): ?int {
		if ($property === null || !preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})(Z?))?$/D', trim($property['value']), $m)) {
			return null;
		}
		$zone = new \DateTimeZone('UTC');
		if (($m[7] ?? '') !== 'Z' && preg_match('/;TZID=("?)([^";:]+)\1/i', $property['header'], $tz)) {
			try {
				$zone = new \DateTimeZone($tz[2]);
			} catch (\Throwable) {
				// An unknown zone name orders as UTC; it never decides access.
			}
		}
		$time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00'), $zone);
		return $time === false ? null : $time->getTimestamp();
	}

	/** The earliest DTSTART of an object's events, for ordering; null without one. */
	public static function start(string $raw): ?int {
		$times = array_filter(array_map(static fn (array $properties): ?int => self::time(self::first($properties, 'DTSTART')), self::components($raw, 'VEVENT')), static fn (?int $time): bool => $time !== null);
		return $times ? min($times) : null;
	}

	/** The DUE of an object's task, for ordering; null without one. */
	public static function due(string $raw): ?int {
		$task = self::components($raw, 'VTODO')[0] ?? null;
		return $task === null ? null : self::time(self::first($task, 'DUE'));
	}

	/** Open: not COMPLETED or CANCELLED, and no COMPLETED date. */
	public static function openTask(string $raw): bool {
		$task = self::components($raw, 'VTODO')[0] ?? null;
		if ($task === null) {
			return false;
		}
		$status = strtoupper(trim(self::first($task, 'STATUS')['value'] ?? ''));
		return !in_array($status, ['COMPLETED', 'CANCELLED'], true) && self::first($task, 'COMPLETED') === null;
	}

	/**
	 * The first LIMIT entries by their key (earliest first, entries without a key last, the native order otherwise).
	 *
	 * @param list<array{key: ?int, entry: array}> $items
	 * @return array{entries: list<array>, complete: bool}
	 */
	public static function earliest(array $items): array {
		usort($items, static fn (array $a, array $b): int => [$a['key'] === null, $a['key'] ?? 0] <=> [$b['key'] === null, $b['key'] ?? 0]);
		return ['entries' => array_column(array_slice($items, 0, self::LIMIT), 'entry'), 'complete' => count($items) <= self::LIMIT];
	}

	/** What the answer tells the model about entries it does not see; null when it sees them all. */
	public static function note(bool $complete, int $withheld, string $more): ?string {
		$parts = [];
		if (!$complete) {
			$parts[] = $more;
		}
		if ($withheld > 0) {
			$parts[] = $withheld === 1 ? '1 entry is marked private or confidential and is not shown.'
				: $withheld . ' entries are marked private or confidential and are not shown.';
		}
		return $parts ? implode(' ', $parts) : null;
	}

	/** An entry's class when the policy may disclose it; null when a list leaves it out. */
	public static function disclosed(ProviderPolicy $policies, array $policy, string $raw): ?string {
		$class = CalendarClassification::sourceClass($raw, $policy['sourceClass']);
		try {
			$policies->assertDisclosure($policy, $class);
		} catch (Problem $error) {
			if ($error->status !== 403) {
				throw $error;
			}
			return null;
		}
		return $class;
	}

	/** A single entry: its class, or a refusal that says why (403). */
	public static function assertEntry(ProviderPolicy $policies, array $policy, string $raw): string {
		$class = self::disclosed($policies, $policy, $raw);
		if ($class === null) {
			throw new Problem(self::WITHHELD_MESSAGE, 403);
		}
		return $class;
	}
}
