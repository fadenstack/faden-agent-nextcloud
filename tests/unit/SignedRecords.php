<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Identity\CloudApi;
use OCA\FadenstackAgent\Providers\EngineJson;
use OCA\FadenstackAgent\Service\Configuration;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

/** A Fadenstack server that signs provenance records as the real one does (ES256, its leaf in x5c) and publishes its anchors. */
trait SignedRecords {
	/** @var list<array{url: string, json: mixed}> what was posted to the server */
	private array $posted = [];

	private static function b64url(string $value): string {
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}

	/** @return array{0: array, 1: array} the signed record as the server returns it, and the anchors that pin its signer */
	private function signedRecord(string $id, string $kind = 'generated', string $media = 'text/plain'): array {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$csr = openssl_csr_new(['commonName' => 'Synthetic provenance signer'], $key, ['digest_alg' => 'sha256']);
		$cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
		openssl_x509_export($cert, $pem);
		$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem));
		$record = (object)['contract' => 'provenance/v1', 'id' => $id, 'media_type' => $media, 'edit_kind' => $kind, 'content_hash' => str_repeat('0', 64), 'hash_key_version' => 1];
		$head = self::b64url(json_encode(['alg' => 'ES256', 'x5c' => [base64_encode($der)]]));
		$body = self::b64url(EngineJson::encode($record));
		openssl_sign($head . '.' . $body, $signature, $key, OPENSSL_ALGO_SHA256);
		$lengthR = ord($signature[3]);
		$r = substr($signature, 4, $lengthR);
		$lengthS = ord($signature[5 + $lengthR]);
		$s = substr($signature, 6 + $lengthR, $lengthS);
		$raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
		return [['record' => $record, 'signature' => $head . '.' . $body . '.' . self::b64url($raw)], ['signing_chains' => [$pem]]];
	}

	private function cloudApi(array $signed, array $anchors): CloudApi {
		$config = $this->createMock(Configuration::class);
		$config->method('get')->willReturn(['enabled' => true, 'serverUrl' => 'https://cloud.test', 'agent' => 'nc', 'development' => false]);
		$respond = function (mixed $value): IResponse {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Content-Type' ? 'application/json' : '');
			$response->method('getBody')->willReturn(json_encode($value));
			return $response;
		};
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(static function (string $url) use ($respond, $anchors): IResponse {
			self::assertSame('https://cloud.test/v1/provenance/anchors', $url);
			return $respond($anchors);
		});
		$client->method('post')->willReturnCallback(function (string $url, array $options) use ($respond, $signed): IResponse {
			self::assertSame('https://cloud.test/v1/agents/nc/provenance/records', $url);
			$this->posted[] = ['url' => $url, 'json' => $options['json']];
			return $respond($signed);
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		return new CloudApi($config, $clients);
	}
}
