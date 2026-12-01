<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\DavMark;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\TestCase;

final class DavMarkTest extends TestCase {
	private static function event(string $lines): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:e\r\nSUMMARY:Review\r\n$lines" . "END:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	private function refused(callable $call, int $status, string $message): void {
		try {
			$call();
			self::fail('Expected a refusal');
		} catch (Problem $error) {
			self::assertSame($status, $error->status);
			self::assertStringContainsString($message, $error->getMessage());
		}
	}

	public function testOnlyAFlaggedEntryWithoutARecordIdIsSigned(): void {
		self::assertFalse(DavMark::signs(self::event(''), null), 'A title and a date alone carry no mark');
		self::assertTrue(DavMark::signs(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\n"), null));
		self::assertTrue(DavMark::signs("BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\r\nitem1.X-FADENSTACK-AI-GENERATED:true\r\nEND:VCARD\r\n", null));
		self::assertFalse(DavMark::signs(self::event("X-FADENSTACK-AI-GENERATED:FALSE\r\n"), null));
	}

	public function testAClientNeverWritesItsOwnRecordId(): void {
		$forged = self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:client-made\r\n");
		$this->refused(fn () => DavMark::signs($forged, null), 400, 'Only the server adds');
		$this->refused(fn () => DavMark::signs($forged, self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:earlier\r\n")), 400, 'Only the server adds');
		$this->refused(fn () => DavMark::signs(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\n"), null), 400, 'once');
	}

	public function testAnEditThatKeepsAnEarlierMarkIsNotSignedAgain(): void {
		$current = self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:rec-\r\n 1\r\nDESCRIPTION:Old\r\n");
		$kept = self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:rec-1\r\nDESCRIPTION:Old, corrected\r\n");
		self::assertFalse(DavMark::signs($kept, $current));
		$remarked = self::event("DESCRIPTION:New text\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\n");
		self::assertTrue(DavMark::signs($remarked, $current));
	}

	public function testTheRecordIdGoesRightAfterTheFlagFoldedAndWithItsLineBreak(): void {
		$id = str_repeat('r', 90);
		$marked = DavMark::withRecord(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nDESCRIPTION:Text\r\n"), $id);
		$line = 'X-FADENSTACK-AI-RECORD-ID:' . $id;
		self::assertSame(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\n" . substr($line, 0, 74) . "\r\n " . substr($line, 74) . "\r\nDESCRIPTION:Text\r\n"), $marked);
		foreach (explode("\r\n", $marked) as $physical) {
			self::assertLessThanOrEqual(75, strlen($physical));
		}
		$lf = "BEGIN:VCARD\nVERSION:3.0\nFN:A\nX-FADENSTACK-AI-GENERATED:TRUE\nNOTE:n\nEND:VCARD\n";
		self::assertSame("BEGIN:VCARD\nVERSION:3.0\nFN:A\nX-FADENSTACK-AI-GENERATED:TRUE\nX-FADENSTACK-AI-RECORD-ID:abc\nNOTE:n\nEND:VCARD\n", DavMark::withRecord($lf, 'abc'));
	}

	public function testAnEarlierRecordIdIsReplacedAndTheRestKeptByteForByte(): void {
		$data = self::event("X-FADENSTACK-AI-RECORD-ID:old-\r\n record\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\nX-KEEP;A=\"b:c\":kept\r\n");
		self::assertSame(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-KEEP;A=\"b:c\":kept\r\n"), DavMark::withoutRecord($data));
		self::assertSame(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:new\r\nX-KEEP;A=\"b:c\":kept\r\n"), DavMark::withRecord($data, 'new'));
	}

	public function testUnusableIdsAndALostFlagSaveNothing(): void {
		$this->refused(fn () => DavMark::withRecord(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\n"), "bad;id\r\nATTENDEE:x"), 503, 'unusable id');
		$this->refused(fn () => DavMark::withRecord(self::event("X-FADENSTACK-AI-GENERATED:TRUE\r\n"), str_repeat('a', 101)), 503, 'unusable id');
		$this->refused(fn () => DavMark::withRecord(self::event(''), 'abc'), 400, 'lost its AI mark');
	}
}
