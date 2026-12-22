<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeList;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A long list is answered in part, never refused. The answer has Calendar's shape: the
 * entries, `complete`, `withheld` and a `note` that says how to narrow it.
 */
final class NativeListTest extends TestCase {
	private const MORE = 'More notes match than the 50 shown, which are the ones changed last. Search with query or choose a category.';

	private static function notes(int $count): array {
		// The app sends them in its own order; the answer orders them by the last change, newest first.
		return array_map(static fn (int $i): array => ['id' => $i + 1, 'modified' => 1797800000 + (($i * 7919) % max(1, $count))], range(0, $count - 1));
	}

	/** A search fits a title with the whole phrase, or with at least half of its words; a person's words are rarely the exact title. */
	public static function searches(): array {
		return [
			'no search' => ['Budget plan 2027', '', 1000],
			'the phrase' => ['Budget plan 2027', 'plan 20', 1000],
			'the phrase in other case' => ['Budget plan 2027', 'BUDGET PLAN', 1000],
			'two of four words' => ['Budget plan 2027', 'the budget for 2027', 2],
			'one of one long word' => ['Budget 2027', 'budget p', 1],
			'one of three words' => ['Budget plan 2027', 'travel budget policy', 0],
			'umlauts in other case' => ['Über die Reisekasse', 'reisekasse ÜBER', 2],
			'only short words count all' => ['ab cd', 'ab xy', 1],
			'no word' => ['Holiday', '!!!', 0],
			'nothing' => ['Holiday', 'nothing', 0],
			'the first ten words only' => ['alpha beta gamma delta epsilon', 'alpha beta gamma delta epsilon one two three four five six seven', 5],
			'repeats count once, in any case' => ['Budget', 'Budget BUDGET budget plan', 1],
			'repeats of short words count once' => ['ab', 'ab ab ab xy', 1],
		];
	}

	#[DataProvider('searches')]
	public function testASearchFitsTheWholePhraseOrHalfItsWords(string $title, string $query, int $score): void {
		self::assertSame($score, NativeList::score($title, $query));
	}

	/** The sort works out each entry's key once, not once per comparison: a search of 5,000 notes stays fast. */
	public function testThePartWorksOutEachKeyOnce(): void {
		$calls = 0;
		$part = NativeList::part(self::notes(5000), 50, static function (array $note) use (&$calls): int {
			$calls++;
			return -$note['modified'];
		});
		self::assertSame(5000, $calls);
		self::assertCount(50, $part['entries']);
	}

	public static function sizes(): array {
		return ['none' => [0, 0, true], 'exactly the limit' => [50, 50, true], 'one more' => [51, 50, false], 'many' => [300, 50, false], 'very many' => [3000, 50, false]];
	}

	#[DataProvider('sizes')]
	public function testAPartIsAnsweredAndSaysWhetherItIsComplete(int $count, int $shown, bool $complete): void {
		$entries = NativeList::entries($count ? self::notes($count) : []);
		$part = NativeList::part($entries, 50, static fn (array $note): int => -$note['modified']);
		self::assertCount($shown, $part['entries']);
		self::assertSame($complete, $part['complete']);
		$answer = NativeList::answer('notes', $part, 0, self::MORE);
		self::assertSame(['notes', 'complete', 'withheld', 'note'], array_keys($answer));
		self::assertSame($complete ? null : self::MORE, $answer['note']);
		self::assertSame(0, $answer['withheld']);
		$changed = array_column($part['entries'], 'modified');
		$newest = array_column(self::notes(max(1, $count)), 'modified');
		rsort($newest);
		self::assertSame($count ? array_slice($newest, 0, 50) : [], $changed, 'the 50 changed last, newest first');
	}

	public function testTheNoteNamesWhatIsWithheld(): void {
		$answer = NativeList::answer('cards', NativeList::part([['id' => 1]], 50), 2, 'unused');
		self::assertTrue($answer['complete']);
		self::assertSame(2, $answer['withheld']);
		self::assertSame('2 entries are not shown, because the configured policy does not let the assistant read them.', $answer['note']);
		$answer = NativeList::answer('cards', NativeList::part(array_map(static fn ($i) => ['id' => $i], range(1, 60)), 50), 1, 'Choose a list with stackId.');
		self::assertSame('Choose a list with stackId. 1 entry is not shown, because the configured policy does not let the assistant read it.', $answer['note']);
	}

	public function testTheOrderIsStableForEqualKeys(): void {
		$entries = [['id' => 3, 'k' => 1], ['id' => 1, 'k' => 1], ['id' => 2, 'k' => 0]];
		self::assertSame([3, 1, 2], array_column(NativeList::part($entries, 50, static fn ($e) => -$e['k'])['entries'], 'id'));
		self::assertSame([3, 1, 2], array_column(NativeList::part($entries, 50)['entries'], 'id'), 'without an order the app\'s order stays');
	}

	public static function malformed(): array {
		return [
			'not a list' => [['a' => ['id' => 1]]],
			'a text' => ['notes'],
			'nothing' => [null],
			'an entry without an ID' => [[['title' => 'x']]],
			'an entry that is not an object' => [[1, 2]],
			'the same ID twice' => [[['id' => 1], ['id' => 1]]],
		];
	}

	#[DataProvider('malformed')]
	public function testAMalformedListIsRefusedNotCut(mixed $value): void {
		try {
			NativeList::entries($value);
			self::fail('A malformed list was accepted.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
		}
	}

	public function testALongListIsNoLongerRefused(): void {
		self::assertCount(3000, NativeList::entries(self::notes(3000)));
	}
}
