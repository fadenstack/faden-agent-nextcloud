<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/DavProviderFixture.php';

use OCA\FadenstackAgent\Providers\DavProvenance;
use OCA\FadenstackAgent\Service\Problem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Writes: the server signs a marked entry at commit time, before the journal and the PUT; nobody else adds a record id. */
final class DavCommitTest extends TestCase {
	use DavProviderFixture;

	private const TOKEN = 'short-cloud-token-0123456789';

	public static function kinds(): array {
		return ['calendar' => ['calendar'], 'tasks' => ['tasks'], 'contacts' => ['contacts']];
	}

	private static function root(string $kind): string {
		return $kind === 'contacts' ? '/remote.php/dav/addressbooks/users/alice/work/' : '/remote.php/dav/calendars/alice/work/';
	}

	private static function data(string $kind, string $extra): string {
		return match ($kind) {
			'calendar' => self::event('new', '20270101T090000Z', $extra),
			'tasks' => self::task('new', $extra),
			'contacts' => self::card('new', $extra),
		};
	}

	/** A create whose collection grants all, whose name is free, and whose current entry is $current for an edit. */
	private function native(string $kind, ?string $current = null): callable {
		return static function (string $method) use ($kind, $current): array {
			return match ($method) {
				'PROPFIND' => [207, self::collection(self::root($kind), $kind === 'contacts' ? 'addressbook' : 'calendar')],
				'GET' => $current === null ? [404] : [200, $current, '"current"'],
				default => [500],
			};
		};
	}

	private function proposal(string $kind): array {
		$state = array_values(array_filter($this->sessionState, static fn ($value) => is_array($value) && isset($value['proposals'])))[0];
		return array_values($state['proposals'])[0];
	}

	#[DataProvider('kinds')]
	public function testASignerFailureSavesNothingAndNeverReachesTheJournalOrThePut(string $kind): void {
		$seen = [];
		$provenance = $this->createMock(DavProvenance::class);
		$provenance->expects(self::once())->method('mark')->willReturnCallback(static function (string $data, string $media, string $edit, string $token) use (&$seen): array {
			$seen = [$data, $media, $edit, $token];
			throw new Problem('A signed origin record could not be obtained or verified. Nothing was saved.', 503);
		});
		$provider = $this->provider($kind, $this->native($kind), $provenance);
		$data = self::data($kind, ($kind === 'contacts' ? 'NOTE' : 'DESCRIPTION') . ":We go through the open points.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\n");
		$filename = $kind === 'contacts' ? 'new.vcf' : 'new.ics';
		$proposal = $provider->propose('create', 'work', $filename, $data);
		self::assertTrue($this->proposal($kind)['sign']);
		$provider->approve($proposal['id']);
		try {
			$provider->commit($proposal['id'], self::TOKEN);
			self::fail('An unsigned marked entry must not be written');
		} catch (Problem $error) {
			self::assertSame(503, $error->status);
		}
		self::assertSame([$data, $kind === 'contacts' ? 'text/vcard' : 'text/calendar', 'generated', self::TOKEN], $seen);
		self::assertSame([], array_filter($this->requests, static fn (array $request): bool => $request['method'] === 'PUT'));
		self::assertNull($provider->attemptId(), 'No journal entry was prepared');
		$this->expectException(Problem::class);
		$provider->commit($proposal['id'], self::TOKEN); // single use: the proposal was consumed
	}

	#[DataProvider('kinds')]
	public function testAnEntryWithOnlyDataValuesIsNotSigned(string $kind): void {
		$provider = $this->provider($kind, $this->native($kind));
		$provider->propose('create', 'work', $kind === 'contacts' ? 'new.vcf' : 'new.ics', self::data($kind, ''));
		self::assertFalse($this->proposal($kind)['sign']);
	}

	public static function scheduling(): array {
		return ['calendar' => ['calendar'], 'tasks' => ['tasks']];
	}

	/** An attendee whose property name is folded across lines (RFC 5545 3.1) is still found: no invitation goes out. */
	#[DataProvider('scheduling')]
	public function testAFoldedAttendeeIsRefusedBeforeAnyWrite(string $kind): void {
		$provider = $this->provider($kind, $this->native($kind));
		try {
			$provider->propose('create', 'work', 'new.ics', self::data($kind, "ATTEN\r\n DEE;CN=Sam:mailto:sam@example.org\r\n"));
			self::fail('A folded attendee must be refused');
		} catch (Problem $error) {
			self::assertSame(400, $error->status);
			self::assertStringContainsString('Attendee notifications', $error->getMessage());
		}
		self::assertSame([], $this->requests);
	}

	#[DataProvider('kinds')]
	public function testAClientMadeRecordIdIsRefusedBeforeAnyWrite(string $kind): void {
		$provider = $this->provider($kind, $this->native($kind));
		try {
			$provider->propose('create', 'work', $kind === 'contacts' ? 'new.vcf' : 'new.ics',
				self::data($kind, "X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:made-up\r\n"));
			self::fail('A client never writes its own record id');
		} catch (Problem $error) {
			self::assertSame(400, $error->status);
			self::assertStringContainsString('Only the server adds', $error->getMessage());
		}
		self::assertSame([], $this->requests, 'Refused before any native request or proposal');
	}

	#[DataProvider('kinds')]
	public function testAnEditKeepsAnEarlierMarkOrHasItSignedAgain(string $kind): void {
		$field = $kind === 'contacts' ? 'NOTE' : 'DESCRIPTION';
		$current = self::data($kind, "$field:Old text.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:earlier\r\n");
		$filename = $kind === 'contacts' ? 'new.vcf' : 'new.ics';
		$kept = $this->provider($kind, $this->native($kind, $current));
		$kept->propose('patch', 'work', $filename, self::data($kind, "$field:Old text, fixed.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:earlier\r\n"), '"current"');
		self::assertFalse($this->proposal($kind)['sign'], 'An exempt edit keeps the earlier mark as it is');
		$this->sessionState = [];
		$renewed = $this->provider($kind, $this->native($kind, $current));
		$renewed->propose('patch', 'work', $filename, self::data($kind, "$field:A new text the agent wrote.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\n"), '"current"');
		self::assertTrue($this->proposal($kind)['sign']);
	}

	public function testReadingOrEditingAWithheldEntryRefusesWithAClearMessage(): void {
		$current = self::event('secret', '20270101T090000Z', "CLASS:PRIVATE\r\n");
		foreach (['patch' => self::event('secret', '20270101T090000Z'), 'delete' => ''] as $operation => $data) {
			try {
				$this->provider('calendar', $this->native('calendar', $current))->propose($operation, 'work', 'secret.ics', $data, '"current"');
				self::fail('A withheld entry cannot be changed');
			} catch (Problem $error) {
				self::assertSame(403, $error->status);
				self::assertStringContainsString('marked private or confidential', $error->getMessage());
			}
		}
	}
}
