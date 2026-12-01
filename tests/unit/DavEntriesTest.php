<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\DavEntries;
use OCA\FadenstackAgent\Providers\NativeRequest;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\TestCase;

final class DavEntriesTest extends TestCase {
	private const NOW = 1796126400; // 2026-12-01T12:00:00Z

	public function testTheDefaultWindowIsSevenDaysBackAndSixtyAhead(): void {
		self::assertSame(['start' => self::NOW - 7 * 86400, 'end' => self::NOW + 60 * 86400], DavEntries::range(null, null, self::NOW));
		self::assertSame(['start' => self::NOW - 7 * 86400, 'end' => self::NOW + 60 * 86400], DavEntries::range('', '', self::NOW));
		self::assertSame('2026-11-24T12:00:00Z', DavEntries::isoTime(self::NOW - 7 * 86400));
	}

	public function testOneBoundSpansTheSameSixtySevenDays(): void {
		$start = gmmktime(0, 0, 0, 3, 1, 2027);
		self::assertSame(['start' => $start, 'end' => $start + 67 * 86400], DavEntries::range('2027-03-01T00:00:00Z', null, self::NOW));
		self::assertSame(['start' => $start - 67 * 86400, 'end' => $start], DavEntries::range(null, '2027-03-01T00:00:00Z', self::NOW));
	}

	public function testTheRangeIsCheckedBeforeAnyRead(): void {
		$cases = [
			['2027-01-02T00:00:00Z', '2027-01-01T00:00:00Z', 'after its start'],
			['2027-01-01T00:00:00Z', '2027-01-01T00:00:00Z', 'after its start'],
			['2026-01-01T00:00:00Z', '2027-02-05T00:00:01Z', 'at most 400 days'],
			['2026-12-01', null, 'UTC times'],
			['2026-02-30T00:00:00Z', null, 'UTC times'],
			['2026-12-01T00:00:00+01:00', null, 'UTC times'],
			['2026-12-01T24:00:00Z', null, 'UTC times'],
		];
		foreach ($cases as [$start, $end, $message]) {
			try {
				DavEntries::range($start, $end, self::NOW);
				self::fail("$start .. $end must be refused");
			} catch (Problem $error) {
				self::assertSame(400, $error->status);
				self::assertStringContainsString($message, $error->getMessage());
			}
		}
		$widest = DavEntries::range('2026-01-01T00:00:00Z', '2027-02-05T00:00:00Z', self::NOW);
		self::assertSame(400 * 86400, $widest['end'] - $widest['start']);
	}

	public function testTheCalendarQueryCarriesTheTimeRangeInsideTheEventFilter(): void {
		$range = DavEntries::range(null, null, self::NOW);
		$request = NativeRequest::calendarObjects('alice', 'work', 'VEVENT', $range);
		self::assertStringContainsString('<c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range start="20261124T120000Z" end="20270130T120000Z"/></c:comp-filter></c:comp-filter>', $request->body);
		self::assertSame('REPORT', $request->method);
		$tasks = NativeRequest::calendarObjects('alice', 'work', 'VTODO');
		self::assertStringContainsString('<c:comp-filter name="VTODO"/>', $tasks->body);
		self::assertStringNotContainsString('time-range', $tasks->body);
	}

	public function testEventsOrderByTheirStartInUtcZonesAndAllDayDates(): void {
		$event = static fn (string $start): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:x\r\n$start\r\nBEGIN:VALARM\r\nDTSTART:19990101T000000Z\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		self::assertSame(gmmktime(9, 0, 0, 12, 3, 2026), DavEntries::start($event('DTSTART:20261203T090000Z')));
		self::assertSame(gmmktime(8, 0, 0, 12, 3, 2026), DavEntries::start($event('DTSTART;TZID=Europe/Berlin:20261203T090000')));
		self::assertSame(gmmktime(0, 0, 0, 12, 3, 2026), DavEntries::start($event('DTSTART;VALUE=DATE:20261203')));
		self::assertSame(gmmktime(9, 0, 0, 12, 3, 2026), DavEntries::start($event('DTSTART;TZID=Unknown/Zone:20261203T090000')));
		self::assertNull(DavEntries::start($event('SUMMARY:No start')));
	}

	public function testOpenTasksExcludeCompletedCancelledAndDatedCompletions(): void {
		$task = static fn (string $lines): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:t\r\n$lines\r\nEND:VTODO\r\nEND:VCALENDAR\r\n";
		self::assertTrue(DavEntries::openTask($task('STATUS:NEEDS-ACTION')));
		self::assertTrue(DavEntries::openTask($task('SUMMARY:No status')));
		self::assertTrue(DavEntries::openTask($task('STATUS:IN-PROCESS')));
		self::assertFalse(DavEntries::openTask($task('STATUS:COMPLETED')));
		self::assertFalse(DavEntries::openTask($task('status:cancelled')));
		self::assertFalse(DavEntries::openTask($task("STATUS:NEEDS-ACTION\r\nCOMPLETED:20261101T100000Z")));
		self::assertSame(gmmktime(0, 0, 0, 12, 5, 2026), DavEntries::due($task('DUE;VALUE=DATE:20261205')));
		self::assertNull(DavEntries::due($task('SUMMARY:Someday')));
	}

	public function testTheCapKeepsTheFiftyEarliestAndPutsEntriesWithoutAKeyLast(): void {
		$items = [['key' => null, 'entry' => ['n' => 'none']]];
		for ($i = 51; $i >= 1; $i--) {
			$items[] = ['key' => $i * 100, 'entry' => ['n' => $i]];
		}
		$shown = DavEntries::earliest($items);
		self::assertFalse($shown['complete']);
		self::assertCount(50, $shown['entries']);
		self::assertSame(range(1, 50), array_column($shown['entries'], 'n'));
		$few = DavEntries::earliest([['key' => null, 'entry' => ['n' => 'none']], ['key' => 5, 'entry' => ['n' => 'five']]]);
		self::assertTrue($few['complete']);
		self::assertSame(['five', 'none'], array_column($few['entries'], 'n'));
	}

	public function testTheNoteSaysWhatTheModelDoesNotSee(): void {
		self::assertNull(DavEntries::note(true, 0, 'More.'));
		self::assertSame('More.', DavEntries::note(false, 0, 'More.'));
		self::assertSame('1 entry is marked private or confidential and is not shown.', DavEntries::note(true, 1, 'More.'));
		self::assertSame('More. 3 entries are marked private or confidential and are not shown.', DavEntries::note(false, 3, 'More.'));
	}
}
