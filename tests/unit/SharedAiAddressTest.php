<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\Addresses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The administrator's AI address: what is accepted, and every upstream URL the relay builds from it. */
final class SharedAiAddressTest extends TestCase {
	public static function refused(): array {
		return [
			'empty' => [''], 'no scheme' => ['ai.example.com/v1'], 'ftp' => ['ftp://ai.example.com/v1'], 'file' => ['file:///etc/passwd'],
			'user' => ['https://user@ai.example.com/v1'], 'password' => ['https://user:secret@ai.example.com/v1'],
			'query' => ['https://ai.example.com/v1?x=1'], 'empty query' => ['https://ai.example.com/v1?'], 'fragment' => ['https://ai.example.com/v1#x'],
			'backslash' => ['https://ai.example.com\\v1'], 'space' => ['https://ai.example.com/v 1'], 'control' => ["https://ai.exa\tmple.com/v1"],
			'dot segment' => ['https://ai.example.com/v1/../admin'], 'single dot' => ['https://ai.example.com/./v1'], 'encoded' => ['https://ai.example.com/v%2F1'],
			'port zero' => ['https://ai.example.com:0/v1'], 'port too high' => ['https://ai.example.com:70000/v1'], 'underscore host' => ['https://ai_x.example.com/v1'],
			'bad ipv6' => ['https://[::g]/v1'], 'long' => ['https://ai.example.com/' . str_repeat('a', 2100)],
		];
	}

	#[DataProvider('refused')]
	public function testAnAddressThatCouldReachSomethingElseIsRefused(string $url): void {
		$this->expectException(Problem::class);
		Address::parse($url);
	}

	public function testTheRoutesAreFixedAndUnderTheSavedAddress(): void {
		$address = Address::parse(' https://AI.Example.com:8443/openai/v1/ ');
		self::assertSame('https://ai.example.com:8443', $address->origin());
		self::assertSame('https://ai.example.com:8443/openai/v1', $address->base());
		self::assertSame('https://ai.example.com:8443/openai/v1/chat/completions', $address->route('chat/completions'));
		self::assertSame('https://ai.example.com:8443/openai/v1/models', $address->route('models'));
		// The SDK's endpointRoot: the base's last /v1 and anything after it is left out.
		self::assertSame('https://ai.example.com:8443/openai/api/show', $address->root('api/show'));
		self::assertSame('https://ai.example.com:8443/openai/version', $address->root('version'));
		self::assertSame(8443, $address->effectivePort());
		self::assertTrue($address->https());
	}

	public function testABaseWithoutV1KeepsItsPathAndTheDefaultPortsApply(): void {
		$ollama = Address::parse('http://localhost:11434');
		self::assertSame('http://localhost:11434/api/ps', $ollama->root('api/ps'));
		self::assertSame('http://localhost:11434/chat/completions', $ollama->route('chat/completions'));
		self::assertSame(443, Address::parse('https://ai.example.com/v1')->effectivePort());
		self::assertSame(80, Address::parse('http://ai.example.com/v1')->effectivePort());
		self::assertSame('https://ai.example.com/v1/', Address::parse('https://ai.example.com/v1/v1')->root(''));
	}

	public function testLoopbackIsKnownByItsSpellingOnly(): void {
		foreach (['http://localhost:11434/v1', 'http://ollama.localhost/v1', 'http://127.0.0.1:8000/v1', 'http://127.9.9.9/v1', 'http://[::1]:8000/v1'] as $url) {
			self::assertTrue(Address::parse($url)->loopbackName(), $url);
		}
		foreach (['http://192.168.1.10/v1', 'http://localhost.example.com/v1', 'http://[::2]/v1', 'http://ai.example.com/v1'] as $url) {
			self::assertFalse(Address::parse($url)->loopbackName(), $url);
		}
		self::assertSame('::1', Address::parse('http://[::1]:8000/v1')->bareHost());
	}

	public function testLocalAddressesIncludeEveryNonInternetRange(): void {
		foreach (['10.1.2.3', '172.16.0.1', '192.168.1.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '100.127.255.255', '198.18.0.1', '0.0.0.0',
			'::1', 'fc00::1', 'fd12::1', 'fe80::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1', 'not-an-ip'] as $ip) {
			self::assertTrue(Addresses::local($ip), $ip);
		}
		foreach (['8.8.8.8', '1.1.1.1', '100.128.0.1', '2001:4860:4860::8888', '::ffff:8.8.8.8'] as $ip) {
			self::assertFalse(Addresses::local($ip), $ip);
		}
		self::assertTrue(Addresses::loopback('::ffff:127.0.0.1'));
		self::assertFalse(Addresses::loopback('10.0.0.1'));
	}
}
