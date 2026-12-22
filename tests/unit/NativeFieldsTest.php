<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeFields;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An answer is built from named fields. A field that is not named is dropped, so a new field
 * of a new app version never reaches the AI. A named field of another type is refused (an unexpected shape is refused
 * in every version).
 */
final class NativeFieldsTest extends TestCase {
	private const BOARD = ['id' => 'int', 'title' => 'string', 'archived' => 'bool', 'changed' => 'utc@lastModified',
		'labels' => ['list', ['id' => 'int', 'title' => 'string']]];

	/** Deck 1.16.9 and 1.19.0 answer the same board; 1.19.0 adds `teamId`, `shareToken`, `externalId` and more. */
	public function testAFieldThatIsNotNamedIsDropped(): void {
		$old = ['id' => 1, 'title' => 'Launch', 'archived' => false, 'lastModified' => 1797899732, 'owner' => ['uid' => 'alice'],
			'labels' => [['id' => 3, 'title' => 'Later', 'color' => '3794ac']], 'users' => [['uid' => 'bob']]];
		$new = [...$old, 'teamId' => null, 'shareToken' => 'a-share-token', 'externalId' => null,
			'labels' => [['id' => 3, 'title' => 'Later', 'color' => '3794ac', 'createdAt' => 1]]];
		$expected = ['id' => 1, 'title' => 'Launch', 'archived' => false, 'changed' => '2026-12-22T00:35:32Z', 'labels' => [['id' => 3, 'title' => 'Later']]];
		self::assertSame($expected, NativeFields::pick($old, self::BOARD));
		self::assertSame($expected, NativeFields::pick($new, self::BOARD));
	}

	public static function unexpected(): array {
		return [
			'a title that is a number' => [['id' => 1, 'title' => 7, 'archived' => false, 'lastModified' => 1, 'labels' => []]],
			'an ID that is a text' => [['id' => 'one', 'title' => 'Launch', 'archived' => false, 'lastModified' => 1, 'labels' => []]],
			'a missing field' => [['id' => 1, 'archived' => false, 'lastModified' => 1, 'labels' => []]],
			'labels that are not a list' => [['id' => 1, 'title' => 'Launch', 'archived' => false, 'lastModified' => 1, 'labels' => ['a' => 1]]],
			'a label that is not an object' => [['id' => 1, 'title' => 'Launch', 'archived' => false, 'lastModified' => 1, 'labels' => ['Later']]],
			'a date that is not a date' => [['id' => 1, 'title' => 'Launch', 'archived' => false, 'lastModified' => 'soon', 'labels' => []]],
			'a list instead of an object' => [[1, 2]],
			'a text instead of an object' => ['board'],
			'nothing' => [null],
		];
	}

	#[DataProvider('unexpected')]
	public function testAnUnexpectedShapeIsRefused(mixed $answer): void {
		try {
			NativeFields::pick($answer, self::BOARD);
			self::fail('An unexpected shape was accepted.');
		} catch (Problem $problem) {
			self::assertSame(503, $problem->status);
			self::assertSame('The app answered in an unexpected shape.', $problem->getMessage(), 'the message names no field or content');
		}
	}

	public function testAnOptionalFieldMayBeMissingOrEmpty(): void {
		$spec = ['id' => 'int', 'due' => '?utc@duedate', 'done' => '?utc'];
		self::assertSame(['id' => 4, 'due' => null, 'done' => null], NativeFields::pick(['id' => 4], $spec));
		self::assertSame(['id' => 4, 'due' => null, 'done' => null], NativeFields::pick(['id' => 4, 'duedate' => null, 'done' => null], $spec));
	}

	/** Dates are UTC, whether the app sends seconds or a date with an offset. */
	public function testDatesAreGivenInUtc(): void {
		$spec = ['due' => 'utc'];
		self::assertSame(['due' => '2027-01-11T09:00:00Z'], NativeFields::pick(['due' => '2027-01-11T09:00:00+00:00'], $spec));
		self::assertSame(['due' => '2027-01-11T08:00:00Z'], NativeFields::pick(['due' => '2027-01-11T09:00:00+01:00'], $spec));
		self::assertSame(['due' => '2026-12-22T00:35:32Z'], NativeFields::pick(['due' => 1797899732], $spec));
		self::assertSame(['due' => null], NativeFields::pick(['due' => 0], ['due' => '?utc']), 'Forms sends 0 for a form that never expires');
	}

	public static function oddDates(): array {
		return [
			'0' => [0], 'below 0' => [-5], 'after the year 9999' => [253402300800], 'the largest number' => [PHP_INT_MAX],
			'a day that does not exist' => ['2026-02-31T00:00:00Z'], 'the year 0' => ['0000-01-01T00:00:00Z'], 'an hour that does not exist' => ['2026-01-01T25:00:00Z'],
		];
	}

	/** A date of 0, below 0 or out of range is no date: null, also where a date is required, so the list is answered. */
	#[DataProvider('oddDates')]
	public function testAnOddDateIsNull(int|string $date): void {
		self::assertSame(['due' => null], NativeFields::pick(['due' => $date], ['due' => 'utc']));
		self::assertSame(['due' => null], NativeFields::pick(['due' => $date], ['due' => '?utc']));
	}

	public function testTheLastDateInRangeIsADate(): void {
		self::assertSame(['due' => '9999-12-31T23:59:59Z'], NativeFields::pick(['due' => 253402300799], ['due' => 'utc']));
		self::assertSame(['due' => '1970-01-01T00:00:01Z'], NativeFields::pick(['due' => 1], ['due' => 'utc']));
	}

	/** A bookmark's address goes to the AI without a user name and password. */
	public function testAnAddressLosesItsUserNameAndPassword(): void {
		$spec = ['url' => 'url'];
		self::assertSame(['url' => 'https://example.com/a?b=c'], NativeFields::pick(['url' => 'https://user:secret@example.com/a?b=c'], $spec));
		self::assertSame(['url' => 'https://example.com/'], NativeFields::pick(['url' => 'https://user@example.com/'], $spec));
		self::assertSame(['url' => 'https://example.com/@me'], NativeFields::pick(['url' => 'https://example.com/@me'], $spec));
		self::assertSame(['url' => 'mailto:team@example.com'], NativeFields::pick(['url' => 'mailto:team@example.com'], $spec));
		// A password may hold an '@': everything up to the last '@' before the first '/', '?' or '#' goes.
		self::assertSame(['url' => 'https://example.org'], NativeFields::pick(['url' => 'https://user:p@ss@example.org'], $spec));
		self::assertSame(['url' => 'https://example.org/a@b?c=d@e#f@g'], NativeFields::pick(['url' => 'https://u@s:p@ss@example.org/a@b?c=d@e#f@g'], $spec));
		self::assertSame(['url' => 'https://example.org?to=a@b'], NativeFields::pick(['url' => 'https://example.org?to=a@b'], $spec));
		self::assertSame(['url' => 'https://example.org#a@b'], NativeFields::pick(['url' => 'https://example.org#a@b'], $spec));
	}

	public function testOtherTypes(): void {
		$spec = ['tags' => 'strings', 'value' => 'scalar', 'id' => 'id'];
		self::assertSame(['tags' => ['a', 'b'], 'value' => 2.5, 'id' => 12], NativeFields::pick(['tags' => ['a', 'b'], 'value' => 2.5, 'id' => '12'], $spec));
		self::assertSame(['tags' => [], 'value' => null, 'id' => 3], NativeFields::pick(['tags' => [], 'value' => null, 'id' => 3], [...$spec, 'value' => '?scalar']));
		$this->expectException(Problem::class);
		NativeFields::pick(['tags' => ['a', 1], 'value' => 1, 'id' => 3], $spec);
	}

	public function testAListOfAnswers(): void {
		self::assertSame([['id' => 1], ['id' => 2]], NativeFields::list([['id' => 1, 'x' => 0], ['id' => 2]], ['id' => 'int']));
		self::assertSame([], NativeFields::list([], ['id' => 'int']));
		$this->expectException(Problem::class);
		NativeFields::list(['a' => ['id' => 1]], ['id' => 'int']);
	}

	public static function forbidden(): array {
		return [['email'], ['emailAddress'], ['shareToken'], ['token'], ['uid'], ['userId'], ['primaryKey'], ['internalPath'],
			['password'], ['submissions'], ['submissionCount'], ['shares'], ['users'], ['acl'], ['participant']];
	}

	/** Never named: e-mail addresses, user IDs, share tokens, internal paths, form answers and their number, member lists. */
	#[DataProvider('forbidden')]
	public function testAFieldThatNeverGoesToTheAiCannotBeNamed(string $field): void {
		$this->expectException(\LogicException::class);
		NativeFields::pick([$field => 'x'], ['value' => 'string@' . $field]);
	}

	#[DataProvider('forbidden')]
	public function testAFieldThatNeverGoesToTheAiCannotBeNamedAsTheOutput(string $field): void {
		$this->expectException(\LogicException::class);
		NativeFields::pick([$field => 'x'], [$field => 'string']);
	}
}
