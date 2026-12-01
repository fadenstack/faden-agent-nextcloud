<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/DavProviderFixture.php';

use OCA\FadenstackAgent\Providers\DavEntries;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\TestCase;

/** List answers of real data: a date window, at most 50 entries, and private entries counted instead of refused. */
final class DavReadTest extends TestCase {
	use DavProviderFixture;

	private const EVENTS = '/remote.php/dav/calendars/alice/work/';
	private const BOOK = '/remote.php/dav/addressbooks/users/alice/work/';

	private function refused(callable $call, int $status, string $message = ''): void {
		try {
			$call();
			self::fail('Expected a refusal');
		} catch (Problem $error) {
			self::assertSame($status, $error->status);
			self::assertStringContainsString($message, $error->getMessage());
		}
	}

	public function testACalendarReadReturnsTheFiftyEarliestAndCountsPrivateEvents(): void {
		$objects = [];
		for ($day = 52; $day >= 1; $day--) {
			$objects[] = [self::EVENTS . "e$day.ics", self::event("e$day", gmdate('Ymd\THis\Z', gmmktime(9, 0, 0, 1, $day, 2027)))];
		}
		$objects[] = [self::EVENTS . 'secret.ics', self::event('secret', '20270101T080000Z', "CLASS:PRIVATE\r\n")];
		$objects[] = [self::EVENTS . 'board.ics', self::event('board', '20270102T080000Z', "CLASS:CONFIDENTIAL\r\n")];
		$calendar = $this->provider('calendar', static fn (string $method) => $method === 'REPORT' ? [207, self::multistatus($objects)] : [404]);

		$answer = $calendar->events('work');

		self::assertCount(50, $answer['events']);
		self::assertFalse($answer['complete']);
		self::assertSame(2, $answer['withheld']);
		self::assertSame(['e1.ics', 'e2.ics', 'e3.ics'], array_slice(array_column($answer['events'], 'filename'), 0, 3));
		self::assertSame('e50.ics', $answer['events'][49]['filename']);
		self::assertStringNotContainsString('secret', json_encode($answer));
		self::assertStringContainsString('Narrow the range with start and end', $answer['note']);
		self::assertStringContainsString('2 entries are marked private or confidential and are not shown.', $answer['note']);
		self::assertSame(['start', 'end'], array_keys($answer['range']));
		$now = time();
		self::assertEqualsWithDelta($now - 7 * 86400, strtotime($answer['range']['start']), 5);
		self::assertEqualsWithDelta($now + 60 * 86400, strtotime($answer['range']['end']), 5);
		self::assertStringContainsString('<c:time-range start="' . DavEntries::caldavTime(strtotime($answer['range']['start'])) . '" end="' . DavEntries::caldavTime(strtotime($answer['range']['end'])) . '"/>', $this->requests[0]['body']);
		self::assertSame('"etag-51"', $answer['events'][0]['revision']);
	}

	public function testAnExplicitRangeIsSentAndNamedInTheAnswer(): void {
		$calendar = $this->provider('calendar', static fn () => [207, self::multistatus([[self::EVENTS . 'a.ics', self::event('a', '20270301T100000Z')]])]);
		$answer = $calendar->events('work', '2027-03-01T00:00:00Z', '2027-04-01T00:00:00Z');
		self::assertTrue($answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertArrayNotHasKey('note', $answer);
		self::assertSame(['start' => '2027-03-01T00:00:00Z', 'end' => '2027-04-01T00:00:00Z'], $answer['range']);
		self::assertStringContainsString('<c:time-range start="20270301T000000Z" end="20270401T000000Z"/>', $this->requests[0]['body']);
	}

	public function testABadRangeIsRefusedBeforeAnyNativeRequest(): void {
		$calendar = $this->provider('calendar', static fn () => [207, self::multistatus([])]);
		$this->refused(fn () => $calendar->events('work', '2027-04-01T00:00:00Z', '2027-03-01T00:00:00Z'), 400, 'after its start');
		$this->refused(fn () => $calendar->events('work', '2026-01-01T00:00:00Z', '2027-06-01T00:00:00Z'), 400, '400 days');
		self::assertSame([], $this->requests);
	}

	public function testOnlyOneOversizedVisibleEventGives413(): void {
		$big = self::event('big', '20270101T090000Z', 'DESCRIPTION:' . str_repeat('x', 70000) . "\r\n");
		$hidden = self::event('hidden', '20270101T090000Z', "CLASS:PRIVATE\r\nDESCRIPTION:" . str_repeat('x', 70000) . "\r\n");
		$withheldOnly = $this->provider('calendar', static fn () => [207, self::multistatus([[self::EVENTS . 'hidden.ics', $hidden]])]);
		self::assertSame(1, $withheldOnly->events('work')['withheld']);
		$oversized = $this->provider('calendar', static fn () => [207, self::multistatus([[self::EVENTS . 'big.ics', $big]])]);
		$this->refused(fn () => $oversized->events('work'), 413, 'too large');
	}

	public function testReadingOneWithheldEventRefusesWithAClearMessage(): void {
		$calendar = $this->provider('calendar', static fn () => [200, self::event('secret', '20270101T080000Z', "CLASS:PRIVATE\r\n"), '"e1"']);
		$this->refused(fn () => $calendar->event('work', 'secret.ics'), 403, 'marked private or confidential');
		$open = $this->provider('calendar', static fn () => [200, self::event('open', '20270101T080000Z'), '"e2"']);
		$event = $open->event('work', 'open.ics');
		self::assertSame(['calendar', 'work', 'open.ics', '"e2"', '"e2"', 'standard'], [$event['provider'], $event['collectionId'], $event['filename'], $event['revision'], $event['etag'], $event['sourceClass']]);
		self::assertSame('nextcloud:calendar:' . rtrim(strtr(base64_encode("work\0open.ics"), '+/', '-_'), '='), $event['resourceId']);
	}

	public function testTasksAreOpenByDefaultAndOrderedByDueWithUndatedLast(): void {
		$objects = [
			[self::EVENTS . 'late.ics', self::task('late', "DUE;VALUE=DATE:20270301\r\nSTATUS:NEEDS-ACTION\r\n")],
			[self::EVENTS . 'someday.ics', self::task('someday')],
			[self::EVENTS . 'soon.ics', self::task('soon', "DUE:20261210T090000Z\r\nSTATUS:IN-PROCESS\r\n")],
			[self::EVENTS . 'done.ics', self::task('done', "DUE;VALUE=DATE:20261201\r\nSTATUS:COMPLETED\r\n")],
			[self::EVENTS . 'dropped.ics', self::task('dropped', "STATUS:CANCELLED\r\n")],
			[self::EVENTS . 'dated.ics', self::task('dated', "COMPLETED:20261120T100000Z\r\n")],
			[self::EVENTS . 'private.ics', self::task('private', "CLASS:PRIVATE\r\n")],
			[self::EVENTS . 'private-done.ics', self::task('private-done', "CLASS:PRIVATE\r\nSTATUS:COMPLETED\r\n")],
		];
		$tasks = $this->provider('tasks', static fn () => [207, self::multistatus($objects)]);
		$open = $tasks->tasks('work');
		self::assertSame(['soon.ics', 'late.ics', 'someday.ics'], array_column($open['tasks'], 'filename'));
		self::assertTrue($open['complete']);
		self::assertSame(1, $open['withheld']);
		self::assertFalse($open['includeCompleted']);
		self::assertSame('1 entry is marked private or confidential and is not shown.', $open['note']);
		$all = $tasks->tasks('work', true);
		self::assertSame(['done.ics', 'soon.ics', 'late.ics', 'someday.ics', 'dropped.ics', 'dated.ics'], array_column($all['tasks'], 'filename'));
		self::assertSame(2, $all['withheld']);
	}

	public function testMoreThanFiftyOpenTasksAreCutNotRefused(): void {
		$objects = [];
		for ($i = 1; $i <= 60; $i++) {
			$objects[] = [self::EVENTS . "t$i.ics", self::task("t$i", gmdate('\D\U\E;\V\A\L\U\E=\D\A\T\E:Ymd', gmmktime(0, 0, 0, 1, 61 - $i, 2027)) . "\r\n")];
		}
		$answer = $this->provider('tasks', static fn () => [207, self::multistatus($objects)])->tasks('work');
		self::assertCount(50, $answer['tasks']);
		self::assertFalse($answer['complete']);
		self::assertSame('t60.ics', $answer['tasks'][0]['filename']);
		self::assertStringContainsString('More tasks match than the 50 shown', $answer['note']);
	}

	public function testAddressBooksAreCutAtFiftyAndExactlyFiftyIsComplete(): void {
		$cards = static fn (int $count): array => array_map(static fn (int $i): array => [self::BOOK . "c$i.vcf", self::card("c$i")], range(1, $count));
		$read = fn (array $objects) => $this->provider('contacts', static fn () => [207, self::multistatus($objects, 'c:address-data', 'urn:ietf:params:xml:ns:carddav')])->read('work');
		$fifty = $read($cards(50));
		self::assertCount(50, $fifty['contacts']);
		self::assertTrue($fifty['complete'], 'Exactly 50 contacts is the whole book');
		$more = $read([...$cards(51), [self::BOOK . 'secret.vcf', self::card('secret', "CLASS:CONFIDENTIAL\r\n")]]);
		self::assertCount(50, $more['contacts']);
		self::assertFalse($more['complete']);
		self::assertSame(1, $more['withheld']);
		self::assertStringContainsString('Use nc_contacts_find', $more['note']);
		$this->refused(fn () => $this->provider('contacts', static fn () => [200, self::card('s', "CLASS:PRIVATE\r\n"), '"c"'])->read('work', 's.vcf'), 403, 'marked private or confidential');
	}

	public function testContactSearchKeepsTwentyAndCountsTheRest(): void {
		$matches = array_map(static fn (int $i): array => [self::BOOK . "m$i.vcf", self::card("m$i")], range(1, 22));
		$matches[] = [self::BOOK . 'secret.vcf', self::card('secret', "CLASS:PRIVATE\r\n")];
		$contacts = $this->provider('contacts', static fn (string $method) => $method === 'PROPFIND'
			? [207, self::collection(self::BOOK, 'addressbook')]
			: [207, self::multistatus($matches, 'c:address-data', 'urn:ietf:params:xml:ns:carddav')]);
		$found = $contacts->find('Person');
		self::assertCount(20, $found['contacts']);
		self::assertFalse($found['complete']);
		self::assertSame(1, $found['withheld']);
		self::assertStringContainsString('longer search text', $found['note']);
	}
}
