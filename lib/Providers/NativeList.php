<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * A long list is answered in part, never refused. The answer has Calendar's shape
 * (CalendarProvider::events): the entries shown, `complete`, `withheld`, and a `note` that says how to narrow the list.
 * Nothing is cut silently. The app's list itself is bounded by its size (NativeRequest::LIST_BYTES), not by a count.
 */
final class NativeList {
	public const LIMIT = 50;
	/** One answer stays below this many bytes of JSON, as one part of a note does, so the chat's history keeps it with the next question. */
	public const BYTES = 50000;

	/**
	 * An app's list: a JSON list of objects with distinct IDs. A malformed list is refused (503), a long one is not.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function entries(mixed $value, string $id = 'id'): array {
		if (!is_array($value) || !array_is_list($value)) {
			throw new Problem('The app sent a malformed list.', 503);
		}
		$seen = [];
		foreach ($value as $entry) {
			if (!is_array($entry)) {
				throw new Problem('The app sent a malformed list.', 503);
			}
			try {
				$key = ContentAuthority::id($entry[$id] ?? null);
			} catch (Problem) {
				throw new Problem('The app sent a malformed list.', 503);
			}
			if (isset($seen[$key])) {
				throw new Problem('Duplicate native content membership.', 503);
			}
			$seen[$key] = true;
		}
		return $value;
	}

	/**
	 * The first `$limit` entries, ordered by `$key` (lowest first, a stable sort), or in the app's order without one.
	 *
	 * @return array{entries: list<array<string, mixed>>, complete: bool}
	 */
	public static function part(array $entries, int $limit = self::LIMIT, ?callable $key = null): array {
		if ($key !== null) {
			usort($entries, static fn (array $a, array $b): int => $key($a) <=> $key($b));
		}
		return ['entries' => array_slice($entries, 0, $limit), 'complete' => count($entries) <= $limit];
	}

	/**
	 * The answer for the AI. `$more` says how to narrow the list; it is given only when the part is not complete.
	 * `$also`: one more note, such as on texts that were cut. `$atLeast`: the entries withheld were counted only up to
	 * where the part stops, so the note says "at least".
	 *
	 * @param array{entries: list<array<string, mixed>>, complete: bool} $part
	 * @return array{complete: bool, withheld: int, note: ?string}
	 */
	public static function answer(string $name, array $part, int $withheld, string $more, ?string $also = null, bool $atLeast = false): array {
		$notes = [];
		if (!$part['complete']) {
			$notes[] = $more;
		}
		if ($withheld > 0) {
			$notes[] = ($atLeast ? 'At least ' : '') . ($withheld === 1 ? '1 entry is not shown, because the configured policy does not let the assistant read it.'
				: $withheld . ' entries are not shown, because the configured policy does not let the assistant read them.');
		}
		if ($also !== null) {
			$notes[] = $also;
		}
		return [$name => $part['entries'], 'complete' => $part['complete'], 'withheld' => $withheld, 'note' => $notes ? implode(' ', $notes) : null];
	}
}
