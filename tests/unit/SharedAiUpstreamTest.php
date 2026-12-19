<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\SharedAi\Address;
use OCA\FadenstackAgent\SharedAi\RelayProblem;
use OCA\FadenstackAgent\SharedAi\Resolver;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCA\FadenstackAgent\SharedAi\Upstream;
use OCP\ICertificateManager;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\TestCase;

/** Where the relay connects and what it sends: pinned addresses, no redirects, verified TLS, the key header (ASVS 5.0 V12.3). */
final class SharedAiUpstreamTest extends TestCase {
	private const KEY = 'sk-live-ABCDEFGHIJKLMNOPQRSTUVWX';
	private SharedAiFakes $store;
	private Settings $settings;

	protected function setUp(): void {
		$this->store = new SharedAiFakes();
		$this->settings = new Settings($this->store->appConfig($this), SharedAiFakes::crypto($this));
	}

	/** @param list<string> $ips */
	private function upstream(array $ips, bool $validator = true, array $system = []): Upstream {
		$hosts = $this->createMock(IRemoteHostValidator::class);
		$hosts->method('isValid')->willReturnCallback(static fn (string $host): bool => $validator || !in_array($host, ['ai.internal', '10.0.0.5', '127.0.0.1'], true));
		$certificates = $this->createMock(ICertificateManager::class);
		$certificates->method('getAbsoluteBundlePath')->willReturn('/var/www/html/data/ca-bundle.crt');
		$resolver = $this->createMock(Resolver::class);
		$resolver->method('resolve')->willReturn($ips);
		return new Upstream($this->settings, $hosts, $certificates, $this->store->config($this, $system), $resolver);
	}

	public function testTheRequestIsPinnedVerifiedAndNeverRedirected(): void {
		$this->settings->save(['mode' => 'shared', 'url' => 'https://ai.example.com/v1', 'model' => 'm', 'key' => self::KEY]);
		$address = Address::parse('https://ai.example.com/v1');
		$prepared = $this->upstream(['203.0.113.7', '2001:db8::7'])->prepare($address, $address->route('chat/completions'), '{"a":1}', true);
		$curl = $prepared['curl'];
		self::assertSame('https://ai.example.com/v1/chat/completions', $curl[CURLOPT_URL]);
		self::assertSame(['ai.example.com:443:203.0.113.7,[2001:db8::7]'], $curl[CURLOPT_RESOLVE]);
		self::assertFalse($curl[CURLOPT_FOLLOWLOCATION]);
		self::assertSame(0, $curl[CURLOPT_MAXREDIRS]);
		self::assertTrue($curl[CURLOPT_SSL_VERIFYPEER]);
		self::assertSame(2, $curl[CURLOPT_SSL_VERIFYHOST]);
		self::assertSame('/var/www/html/data/ca-bundle.crt', $curl[CURLOPT_CAINFO]);
		self::assertSame('', $curl[CURLOPT_PROXY], 'No proxy from the environment.');
		self::assertContains('Authorization: Bearer ' . self::KEY, $curl[CURLOPT_HTTPHEADER]);
		self::assertContains('Accept: text/event-stream', $curl[CURLOPT_HTTPHEADER]);
		self::assertSame('{"a":1}', $curl[CURLOPT_POSTFIELDS]);
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			self::assertSame('http,https', $curl[CURLOPT_PROTOCOLS_STR]);
		}
		self::assertSame(self::KEY, $prepared['key']);
	}

	public function testAzureGetsItsApiKeyHeaderAndAServiceWithoutKeyGetsNone(): void {
		$this->settings->save(['mode' => 'shared', 'url' => 'https://res.openai.azure.com/openai/v1', 'model' => 'm', 'kind' => 'azure-openai', 'key' => self::KEY]);
		$address = Address::parse('https://res.openai.azure.com/openai/v1');
		$headers = $this->upstream(['203.0.113.7'])->prepare($address, $address->route('models'), null, false)['curl'][CURLOPT_HTTPHEADER];
		self::assertContains('api-key: ' . self::KEY, $headers);
		self::assertEmpty(array_filter($headers, static fn (string $h): bool => str_starts_with($h, 'Authorization')));
		$this->settings->save(['removeKey' => true, 'kind' => 'ollama']);
		$headers = $this->upstream(['203.0.113.7'])->prepare($address, $address->route('models'), null, false)['curl'][CURLOPT_HTTPHEADER];
		self::assertEmpty(array_filter($headers, static fn (string $h): bool => stripos($h, 'key') !== false || str_starts_with($h, 'Authorization')));
	}

	public function testNextcloudsProxyIsUsedUnlessTheHostIsExcluded(): void {
		$this->settings->save(['mode' => 'shared', 'url' => 'https://ai.example.com/v1', 'model' => 'm']);
		$address = Address::parse('https://ai.example.com/v1');
		$curl = $this->upstream(['203.0.113.7'], true, ['proxy' => 'proxy.example.com:3128', 'proxyuserpwd' => 'u:p'])->prepare($address, $address->route('models'), null, false)['curl'];
		self::assertSame('proxy.example.com:3128', $curl[CURLOPT_PROXY]);
		self::assertSame('u:p', $curl[CURLOPT_PROXYUSERPWD]);
		self::assertArrayNotHasKey(CURLOPT_RESOLVE, $curl);
		$curl = $this->upstream(['203.0.113.7'], true, ['proxy' => 'proxy.example.com:3128', 'proxyexclude' => ['.example.com']])->prepare($address, $address->route('models'), null, false)['curl'];
		self::assertSame('', $curl[CURLOPT_PROXY]);
		self::assertArrayHasKey(CURLOPT_RESOLVE, $curl);
	}

	public function testLocalAddressesNeedTheTickAndPlainHttpGoesOnlyToThisComputerOrAnAllowedLocalAddress(): void {
		$this->settings->save(['mode' => 'shared', 'url' => 'https://ai.internal/v1', 'model' => 'm']);
		$this->assertRefused(RelayProblem::LOCAL_REFUSED, $this->upstream(['10.0.0.5'], false), 'https://ai.internal/v1');
		// A public name that resolves to a local address: the address is checked too.
		$this->assertRefused(RelayProblem::LOCAL_REFUSED, $this->upstream(['10.0.0.5'], false), 'https://ai.example.com/v1');
		$this->settings->save(['local' => true]);
		self::assertSame(['10.0.0.5'], $this->upstream(['10.0.0.5'], false)->target(Address::parse('https://ai.internal/v1')));

		$this->settings->save(['url' => 'http://localhost:11434/v1', 'plainHttp' => true, 'local' => false]);
		$this->assertRefused(RelayProblem::LOCAL_REFUSED, $this->upstream(['127.0.0.1'], false), 'http://localhost:11434/v1');
		self::assertSame(['127.0.0.1'], $this->upstream(['127.0.0.1'])->target(Address::parse('http://localhost:11434/v1')));
		// localhost must mean this computer: a resolver answer elsewhere is refused for plain http.
		$this->assertRefused(RelayProblem::PLAIN_HTTP_REFUSED, $this->upstream(['203.0.113.7']), 'http://localhost:11434/v1');
		$this->settings->save(['plainHttp' => false, 'url' => 'https://ai.example.com/v1']);
		$this->assertRefused(RelayProblem::PLAIN_HTTP_REFUSED, $this->upstream(['127.0.0.1']), 'http://localhost:11434/v1');
		$this->assertRefused(RelayProblem::UNREACHABLE, $this->upstream([]), 'https://ai.example.com/v1');
	}

	private function assertRefused(string $code, Upstream $upstream, string $url): void {
		try {
			$upstream->target(Address::parse($url));
			self::fail('Reached ' . $url);
		} catch (RelayProblem $problem) {
			self::assertSame($code, $problem->reason);
		}
	}

	public function testRefusalsAndRedirectsGetTheRelaysOwnText(): void {
		self::assertNull(Upstream::problemFor(200, null));
		self::assertNull(Upstream::problemFor(400, null));
		self::assertSame(RelayProblem::REDIRECT, Upstream::problemFor(302, null)?->reason);
		self::assertSame(502, Upstream::problemFor(307, null)?->status);
		self::assertSame(RelayProblem::KEY_REFUSED, Upstream::problemFor(401, null)?->reason);
		self::assertSame(RelayProblem::KEY_REFUSED, Upstream::problemFor(403, null)?->reason);
		self::assertSame(7, Upstream::problemFor(429, 7)?->retryAfter);
		self::assertSame(RelayProblem::INVALID_ANSWER, Upstream::problemFor(0, null)?->reason);
		self::assertSame(RelayProblem::TIMEOUT, Upstream::transport(CURLE_OPERATION_TIMEDOUT)->reason);
		self::assertSame(RelayProblem::TLS, Upstream::transport(CURLE_SSL_PEER_CERTIFICATE)->reason);
		self::assertSame(RelayProblem::UNREACHABLE, Upstream::transport(CURLE_COULDNT_CONNECT)->reason);
		self::assertSame(RelayProblem::UNREACHABLE, Upstream::transport(CURLE_WRITE_ERROR)->reason);
		self::assertSame(['retry-after', '30'], Upstream::header("Retry-After: 30\r\n"));
		self::assertNull(Upstream::header("HTTP/1.1 200 OK\r\n"));
		self::assertNull(Upstream::retryAfter('Wed, 21 Oct 2026 07:28:00 GMT'));
		self::assertNull(Upstream::retryAfter('99999'));
	}

	public function testAKeyTheServiceEscapedInItsJsonNeverPasses(): void {
		// Every character as \uXXXX: the raw text holds neither the key nor its first eight characters.
		$escaped = implode('', array_map(static fn (string $char): string => sprintf('\\u%04x', ord($char)), str_split(self::KEY)));
		$raw = '{"error":{"message":"Incorrect API key provided: ' . $escaped . '"}}';
		self::assertFalse(Upstream::leaks($raw, self::KEY));
		$body = Upstream::errorBody(400, $raw, self::KEY);
		self::assertStringNotContainsString(substr(self::KEY, 0, 8), $body);
		self::assertSame(RelayProblem::ERROR, json_decode($body, true)['error']['code']);

		// A slash escaped as \/ hides the key and its first eight characters from the raw check.
		$slashed = 'sk-live/0123456789abcdef';
		$raw = '{"error":{"message":"key sk-live\\/0123456789abcdef refused"}}';
		self::assertFalse(Upstream::leaks($raw, $slashed));
		$body = Upstream::errorBody(400, $raw, $slashed);
		self::assertStringNotContainsString('sk-live/', $body);
		self::assertSame(RelayProblem::ERROR, json_decode($body, true)['error']['code']);

		// A quote stays escaped when the text is encoded again; the decoded string still shows the key.
		$quoted = 'sk-"quoted"-0123456789';
		$raw = '{"error":{"message":"key ' . substr(json_encode($quoted), 1, -1) . '"}}';
		self::assertFalse(Upstream::leaks($raw, $quoted));
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(400, $raw, $quoted), true)['error']['code']);

		// A name can carry it as well.
		$raw = '{"error":{"' . $escaped . '":"refused"}}';
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(400, $raw, self::KEY), true)['error']['code']);
	}

	/** Only the service's words and codes reach the panel: no account id, provider or other field (deny by default, ASVS 5.0 V16.5.1). */
	public function testAnErrorPassesOnlyItsTextCodeAndType(): void {
		// The shape of a public provider's 404: the account behind the key and the upstream provider ride along.
		$raw = '{"error":{"message":"This model was retired. Pick another.","code":404,"metadata":{"provider_name":"Example AI","raw":"internal host 10.0.0.7"}},"user_id":"user_0000000000000000000000000"}';
		$body = Upstream::errorBody(404, $raw, self::KEY);
		self::assertSame('{"error":{"message":"This model was retired. Pick another.","code":404}}', $body);
		foreach (['user_id', 'user_0000', 'metadata', 'Example AI', '10.0.0.7'] as $dropped) {
			self::assertStringNotContainsString($dropped, $body);
		}
		// The other two shapes the panel reads keep their shape; a code that is no short token does not pass.
		self::assertSame('{"error":"model \'x\' not found"}', Upstream::errorBody(404, '{"error":"model \'x\' not found","host":"gpu-7.internal"}', null));
		self::assertSame('{"object":"error","message":"bad request","type":"BadRequestError","code":400}',
			Upstream::errorBody(400, '{"object":"error","message":"bad request","type":"BadRequestError","param":"internal path /srv/x","code":400}', null));
		self::assertSame('{"error":{"type":"invalid_request_error"}}', Upstream::errorBody(400, '{"error":{"type":"invalid_request_error","code":"not a token: /srv/x"}}', null));
		// The text is cut as the SDK cuts an endpoint's text; a body with nothing the panel reads gets the relay's own.
		$long = json_decode(Upstream::errorBody(400, '{"error":{"message":"' . str_repeat('é', 400) . '"}}', null), true)['error']['message'];
		self::assertSame(str_repeat('é', Upstream::MAX_ERROR_TEXT) . '...', $long);
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(500, '{"detail":"internal host 10.0.0.7","user_id":"user_1"}', null), true)['error']['code']);
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(500, '{"error":{"metadata":{"user_id":"user_1"}}}', null), true)['error']['code']);
	}

	public function testAnErrorTextThatRepeatsTheKeyNeverPasses(): void {
		$echo = '{"error":{"message":"Incorrect API key provided: ' . substr(self::KEY, 0, 8) . '****WX"}}';
		$body = Upstream::errorBody(400, $echo, self::KEY);
		self::assertStringNotContainsString(substr(self::KEY, 0, 8), $body);
		self::assertSame(RelayProblem::ERROR, json_decode($body, true)['error']['code']);
		self::assertStringNotContainsString(self::KEY, Upstream::errorBody(500, 'key=' . self::KEY, self::KEY));
		self::assertSame('{"error":{"message":"model not found"}}', Upstream::errorBody(404, '{"error":{"message":"model not found"}}', self::KEY));
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(500, '<html>proxy</html>', null), true)['error']['code']);
		self::assertSame(RelayProblem::ERROR, json_decode(Upstream::errorBody(500, '{"a":"' . str_repeat('x', 20000) . '"}', null), true)['error']['code']);
		self::assertTrue(Upstream::leaks('…' . self::KEY . '…', self::KEY));
		self::assertFalse(Upstream::leaks('nothing', null));
		self::assertFalse(Upstream::leaks('short', 'abc'));
	}
}
