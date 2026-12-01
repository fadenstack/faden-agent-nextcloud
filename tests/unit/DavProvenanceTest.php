<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Identity\CloudApi;
use OCA\FadenstackAgent\Providers\DavProvenance;
use OCA\FadenstackAgent\Providers\EngineJson;
use OCA\FadenstackAgent\Providers\EngineProvenance;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileProvenance;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

/** The record id of a calendar event, task or contact: the real signer, pinned anchors and signature check. */
final class DavProvenanceTest extends TestCase {
	private const TOKEN = 'short-cloud-token-0123456789';
	private const EVENT = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:e\r\nSUMMARY:Review\r\nDESCRIPTION:We go through the open points.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

	/** @var list<array{url: string, json: ?array}> */
	private array $sent = [];

	private static function b64(string $value): string {
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}

	/** A synthetic signer: an ES256 JWS over the record with its leaf certificate, and the anchors that pin it. */
	private static function signer(string $id, string $media, string $kind): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$csr = openssl_csr_new(['commonName' => 'Synthetic origin signer'], $key, ['digest_alg' => 'sha256']);
		$cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
		openssl_x509_export($cert, $pem);
		$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
		$record = (object)['contract' => 'provenance/v1', 'id' => $id, 'media_type' => $media, 'edit_kind' => $kind];
		$head = self::b64(json_encode(['alg' => 'ES256', 'x5c' => [base64_encode($der)]]));
		$body = self::b64(EngineJson::encode($record));
		openssl_sign($head . '.' . $body, $signature, $key, OPENSSL_ALGO_SHA256);
		$lengthR = ord($signature[3]);
		$r = substr($signature, 4, $lengthR);
		$lengthS = ord($signature[5 + $lengthR]);
		$s = substr($signature, 6 + $lengthR, $lengthS);
		$raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
		return [json_encode(['record' => $record, 'signature' => $head . '.' . $body . '.' . self::b64($raw)]), json_encode(['signing_chains' => [$pem]])];
	}

	private function response(int $status, string $body): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Content-Type' ? 'application/json' : '');
		$response->method('getBody')->willReturn($body);
		return $response;
	}

	/** @param ?string $records null: the signer answers 503; $anchors null: the record's own anchors */
	private function service(?string $records, ?string $anchors = null, bool $enabled = true): DavProvenance {
		$config = $this->createMock(Configuration::class);
		$config->method('get')->willReturn(['serverUrl' => 'https://cloud.test', 'agent' => 'nc', 'development' => false]);
		$config->method('fileProvenanceEnabled')->willReturn($enabled);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $options) use ($records): IResponse {
			$this->sent[] = ['url' => $url, 'json' => $options['json'] ?? null, 'auth' => $options['headers']['Authorization'] ?? null];
			return $records === null ? $this->response(503, '{}') : $this->response(200, $records);
		});
		$client->method('get')->willReturnCallback(function (string $url) use ($anchors): IResponse {
			$this->sent[] = ['url' => $url, 'json' => null];
			return $this->response(200, $anchors ?? '{}');
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		return new DavProvenance(new EngineProvenance(new CloudApi($config, $clients)));
	}

	public function testTheRecordIdIsSignedOverTheEntryWithoutItAndPutNextToTheFlag(): void {
		[$records, $anchors] = self::signer('rec-0001', 'text/calendar', 'generated');
		// An earlier record id the data still had is not part of the hash and is replaced.
		$stale = str_replace("X-FADENSTACK-AI-GENERATED:TRUE\r\n", "X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:stale\r\n", self::EVENT);
		$marked = $this->service($records, $anchors)->mark($stale, 'text/calendar', 'generated', self::TOKEN);
		self::assertSame('rec-0001', $marked['recordId']);
		self::assertSame(str_replace("X-FADENSTACK-AI-GENERATED:TRUE\r\n", "X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:rec-0001\r\n", self::EVENT), $marked['content']);
		self::assertSame('https://cloud.test/v1/agents/nc/provenance/records', $this->sent[0]['url']);
		self::assertSame(['content_sha256' => hash('sha256', FileProvenance::normalizeText(self::EVENT)), 'media_type' => 'text/calendar', 'edit_kind' => 'generated'], $this->sent[0]['json']);
		self::assertSame('Bearer ' . self::TOKEN, $this->sent[0]['auth']);
		self::assertSame('https://cloud.test/v1/provenance/anchors', $this->sent[1]['url']);
		self::assertStringNotContainsString('open points', json_encode($this->sent), 'Only the hash leaves Nextcloud');
	}

	public function testAContactEditIsARewrittenVcardRecord(): void {
		[$records, $anchors] = self::signer('rec-2', 'text/vcard', 'rewritten');
		$vcard = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\r\nNOTE:Met at the fair\\, wants a demo.\r\nX-FADENSTACK-AI-GENERATED:TRUE\r\nEND:VCARD\r\n";
		$marked = $this->service($records, $anchors)->mark($vcard, 'text/vcard', 'rewritten', self::TOKEN);
		self::assertStringContainsString("X-FADENSTACK-AI-GENERATED:TRUE\r\nX-FADENSTACK-AI-RECORD-ID:rec-2\r\nEND:VCARD", $marked['content']);
		self::assertSame('text/vcard', $this->sent[0]['json']['media_type']);
	}

	public function testASignerFailureSavesNothing(): void {
		foreach ([fn () => $this->service(null), fn () => $this->service(self::signer('rec-1', 'text/calendar', 'generated')[0], self::signer('other', 'text/calendar', 'generated')[1]),
			fn () => $this->service(self::signer('rec-1', 'text/calendar', 'rewritten')[0], self::signer('rec-1', 'text/calendar', 'rewritten')[1])] as $case) {
			try {
				$case()->mark(self::EVENT, 'text/calendar', 'generated', self::TOKEN);
				self::fail('An unsigned, unpinned or mismatched record must not be written');
			} catch (Problem $error) {
				self::assertSame(503, $error->status);
				self::assertSame('A signed origin record could not be obtained or verified. Nothing was saved.', $error->getMessage());
			}
		}
	}

	public function testWithoutATokenNothingIsSentOrSaved(): void {
		try {
			$this->service('{}')->mark(self::EVENT, 'text/calendar', 'generated', '');
			self::fail('A marked entry needs the signed-in person');
		} catch (Problem $error) {
			self::assertSame(401, $error->status);
		}
		self::assertSame([], $this->sent);
	}

	public function testTheFilesMarkingSwitchDoesNotTurnOffAnEntrysRecord(): void {
		// Files' marks can be turned off with the development option; a released app's marks cannot.
		[$records, $anchors] = self::signer('rec-0003', 'text/calendar', 'generated');
		$marked = $this->service($records, $anchors, false)->mark(self::EVENT, 'text/calendar', 'generated', self::TOKEN);
		self::assertSame('rec-0003', $marked['recordId']);
		self::assertStringContainsString("X-FADENSTACK-AI-RECORD-ID:rec-0003\r\n", $marked['content']);
	}
}
