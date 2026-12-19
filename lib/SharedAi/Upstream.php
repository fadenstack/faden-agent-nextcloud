<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCA\FadenstackAgent\Service\Problem;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\Security\IRemoteHostValidator;

/**
 * Every request to the AI service, with the protections Nextcloud's own client has: its proxy settings, its certificate
 * bundle, verification on, no redirects, only http and https, and local addresses only when the administrator allows
 * them. The host is resolved once and curl connects to exactly the checked addresses (ASVS 5.0 V12.3.1, V12.3.2,
 * V12.3.4). Plain http goes only to this computer or to an allowed local address, and only with its tick.
 */
class Upstream {
	public const MAX_ERROR_BYTES = 16384;
	/** At most this many characters of a service's error text reach the panel, as the SDK keeps of an endpoint's text. */
	public const MAX_ERROR_TEXT = 300;
	/** A service's error code or type passes only as such a token, as the SDK's `safeEndpointCode`. */
	private const ERROR_TOKEN = '/^[A-Za-z0-9_.:-]{1,64}$/';
	private const USER_AGENT = 'Fadenstack-Agent-Nextcloud';

	public function __construct(
		private Settings $settings,
		private IRemoteHostValidator $hosts,
		private ICertificateManager $certificates,
		private IConfig $config,
		private Resolver $resolver,
	) {
	}

	/**
	 * The checked target and the curl options of one request; `key` is only for the leak check of error texts.
	 *
	 * @return array{curl: array<int, mixed>, key: ?string}
	 * @throws RelayProblem
	 */
	public function prepare(Address $address, string $url, ?string $body, bool $sse): array {
		try {
			$key = $this->settings->key();
		} catch (Problem $problem) {
			throw new RelayProblem(RelayProblem::KEY_UNREADABLE, 503, $problem->getMessage());
		}
		$ips = $this->target($address);
		$headers = ['Accept: ' . ($sse ? 'text/event-stream' : 'application/json'), 'User-Agent: ' . self::USER_AGENT, 'Expect:'];
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		if ($key !== null) {
			// The SDK's dialect decides the header: Azure OpenAI's api-key, Bearer for every other kind.
			$headers[] = $this->settings->kind() === 'azure-openai' ? 'api-key: ' . $key : 'Authorization: Bearer ' . $key;
		}
		$curl = [
			CURLOPT_URL => $url,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_MAXREDIRS => 0,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CAINFO => $this->certificates->getAbsoluteBundlePath(),
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_NOSIGNAL => true,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
		];
		$curl += defined('CURLOPT_PROTOCOLS_STR')
			? [CURLOPT_PROTOCOLS_STR => 'http,https', CURLOPT_REDIR_PROTOCOLS_STR => 'http,https']
			: [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
		if ($body !== null) {
			$curl[CURLOPT_POST] = true;
			$curl[CURLOPT_POSTFIELDS] = $body;
		}
		$proxy = $this->config->getSystemValueString('proxy', '');
		if ($proxy !== '' && !$this->excluded($address->bareHost())) {
			// The proxy connects; the address check above still applies, as for Nextcloud's own client.
			$curl[CURLOPT_PROXY] = $proxy;
			$auth = $this->config->getSystemValueString('proxyuserpwd', '');
			if ($auth !== '') {
				$curl[CURLOPT_PROXYUSERPWD] = $auth;
			}
		} else {
			// No proxy from the environment either, and only the checked addresses.
			$curl[CURLOPT_PROXY] = '';
			if (filter_var($address->bareHost(), FILTER_VALIDATE_IP) === false) {
				$curl[CURLOPT_RESOLVE] = [$address->bareHost() . ':' . $address->effectivePort() . ':'
					. implode(',', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $ips))];
			}
		}
		return ['curl' => $curl, 'key' => $key];
	}

	/**
	 * Resolves the host and checks every address. Without the administrator's tick, Nextcloud's IRemoteHostValidator must
	 * accept the name and each address (it also honours Nextcloud's own allow_local_remote_servers).
	 *
	 * @return list<string>
	 * @throws RelayProblem
	 */
	public function target(Address $address): array {
		$local = $this->settings->localAllowed();
		$host = $address->bareHost();
		if (!$local && !$this->hosts->isValid($host)) {
			throw self::localRefused();
		}
		$ips = $this->resolver->resolve($host);
		if ($ips === []) {
			throw new RelayProblem(RelayProblem::UNREACHABLE, 502, 'The AI service\'s address cannot be found.');
		}
		foreach ($ips as $ip) {
			if (!$local && !$this->hosts->isValid($ip)) {
				throw self::localRefused();
			}
			if (!$address->https() && (!$this->settings->plainHttpAllowed() || !(Addresses::loopback($ip) || ($local && Addresses::local($ip))))) {
				throw new RelayProblem(RelayProblem::PLAIN_HTTP_REFUSED, 502, 'Plain http goes only to this computer or to an allowed local address. Ask your administrator to use https.');
			}
		}
		return $ips;
	}

	/**
	 * One short request (the model list and the three probes): its status, type and at most $max bytes.
	 *
	 * @return array{status: int, type: string, retryAfter: ?int, body: string, key: ?string}
	 * @throws RelayProblem
	 */
	public function send(Address $address, string $url, ?string $body, int $max, int $timeout = 10): array {
		$prepared = $this->prepare($address, $url, $body, false);
		$buffer = '';
		$tooLarge = false;
		$type = '';
		$retryAfter = null;
		$handle = curl_init();
		curl_setopt_array($handle, $prepared['curl'] + [
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$type, &$retryAfter): int {
				$header = self::header($line);
				if ($header !== null) {
					[$name, $value] = $header;
					if ($name === 'content-type') {
						$type = $value;
					} elseif ($name === 'retry-after') {
						$retryAfter = self::retryAfter($value);
					}
				}
				return strlen($line);
			},
			CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use (&$buffer, &$tooLarge, $max): int {
				if (strlen($buffer) + strlen($data) > $max) {
					$tooLarge = true;
					return 0;
				}
				$buffer .= $data;
				return strlen($data);
			},
		]);
		curl_exec($handle);
		$errno = curl_errno($handle);
		$status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		if ($tooLarge) {
			throw new RelayProblem(RelayProblem::TOO_LARGE, 502, 'The AI service\'s answer is too large.');
		}
		if ($errno !== 0) {
			throw self::transport($errno);
		}
		return ['status' => $status, 'type' => $type, 'retryAfter' => $retryAfter, 'body' => $buffer, 'key' => $prepared['key']];
	}

	/** A header line as [lower-case name, trimmed value], or null for the status line and the blank line. */
	public static function header(string $line): ?array {
		$at = strpos($line, ':');
		if ($at === false || str_starts_with($line, 'HTTP/')) {
			return null;
		}
		return [strtolower(trim(substr($line, 0, $at))), trim(substr($line, $at + 1))];
	}

	public static function retryAfter(string $value): ?int {
		return ctype_digit($value) && (int)$value <= 3600 ? (int)$value : null;
	}

	/** The relay's own answer for a status whose service text must not pass; null for 2xx and other errors. */
	public static function problemFor(int $status, ?int $retryAfter): ?RelayProblem {
		return match (true) {
			$status >= 300 && $status < 400 => new RelayProblem(RelayProblem::REDIRECT, 502, 'The AI service answered with a redirect. Ask your administrator to check the address.'),
			// Providers repeat parts of the key in these texts: never pass them (brief B).
			$status === 401, $status === 403 => new RelayProblem(RelayProblem::KEY_REFUSED, $status, 'The AI service refused the key. Ask your administrator to check it.'),
			$status === 429 => new RelayProblem(RelayProblem::RATE_LIMITED, 429, 'The AI service is busy or its limit is reached. Try again in a moment.', $retryAfter),
			$status < 100 || $status > 599 => new RelayProblem(RelayProblem::INVALID_ANSWER, 502, 'The AI service gave an invalid answer.'),
			default => null,
		};
	}

	/**
	 * The body of another error: only the service's own words and codes, when the body is small and repeats no part of
	 * the key, else the relay's own. The key is looked for in the raw text, in the re-encoded text and in every decoded
	 * name and string: a service can escape it (`\/`, `\u0073`), and decoding makes it readable again (ASVS 5.0 V16.5.1).
	 * Nothing else passes (deny by default): a service's error can carry account ids, provider names, hosts or paths.
	 */
	public static function errorBody(int $status, string $raw, #[\SensitiveParameter] ?string $key): string {
		$generic = json_encode((new RelayProblem(RelayProblem::ERROR, $status, 'The AI service answered with an error (HTTP ' . $status . ').'))->body(), JSON_THROW_ON_ERROR);
		if ($raw === '' || strlen($raw) > self::MAX_ERROR_BYTES || self::leaks($raw, $key)) {
			return $generic;
		}
		try {
			$value = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $generic;
		}
		if (!$value instanceof \stdClass) {
			return $generic;
		}
		$encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
		if ($encoded === false || self::leaks($encoded, $key) || self::leaks(implode("\n", self::texts($value)), $key)) {
			return $generic;
		}
		$kept = self::errorFields($value);
		if ($kept === null) {
			return $generic;
		}
		$encoded = json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return $encoded === false || self::leaks($encoded, $key) ? $generic : $encoded;
	}

	/**
	 * The fields of an error the panel reads, in the shape the service sent (the SDK reads these three): `{"error": text}`,
	 * `{"error": {message, code, type}}` and `{"object": "error", message, code, type}`. The text is cut to
	 * self::MAX_ERROR_TEXT characters; a code or type passes only as a short token. Null when none is left.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function errorFields(\stdClass $value): ?array {
		$error = $value->error ?? null;
		if (is_string($error)) {
			return $error === '' ? null : ['error' => self::errorText($error)];
		}
		$source = $error instanceof \stdClass ? $error : (($value->object ?? null) === 'error' ? $value : null);
		if ($source === null) {
			return null;
		}
		$fields = [];
		if (is_string($source->message ?? null) && $source->message !== '') {
			$fields['message'] = self::errorText($source->message);
		}
		foreach (['type', 'code'] as $name) {
			$item = $source->{$name} ?? null;
			if (is_int($item) || (is_string($item) && preg_match(self::ERROR_TOKEN, $item) === 1)) {
				$fields[$name] = $item;
			}
		}
		if ($fields === []) {
			return null;
		}
		return $error instanceof \stdClass ? ['error' => $fields] : ['object' => 'error', ...$fields];
	}

	private static function errorText(string $text): string {
		return mb_strlen($text) <= self::MAX_ERROR_TEXT ? $text : mb_substr($text, 0, self::MAX_ERROR_TEXT) . '...';
	}

	/**
	 * Every name and string in a decoded JSON value (the decoder's depth limit bounds the walk).
	 *
	 * @return list<string>
	 */
	private static function texts(mixed $value): array {
		if (is_string($value)) {
			return [$value];
		}
		if (!is_array($value) && !$value instanceof \stdClass) {
			return [];
		}
		$texts = [];
		foreach ((array)$value as $name => $item) {
			$texts[] = (string)$name;
			array_push($texts, ...self::texts($item));
		}
		return $texts;
	}

	/** Whether a text repeats the key or its first eight characters. */
	public static function leaks(string $text, #[\SensitiveParameter] ?string $key): bool {
		if ($key === null || $key === '') {
			return false;
		}
		return str_contains($text, $key) || (strlen($key) >= 16 && str_contains($text, substr($key, 0, 8)));
	}

	/** curl's error, without its text (which can name the address). */
	public static function transport(int $errno): RelayProblem {
		return match ($errno) {
			CURLE_OPERATION_TIMEDOUT => new RelayProblem(RelayProblem::TIMEOUT, 504, 'The AI service did not answer in time.'),
			// PHP's names; CURLE_SSL_PEER_CERTIFICATE is libcurl's CURLE_PEER_FAILED_VERIFICATION (60).
			CURLE_SSL_CONNECT_ERROR, CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT_BADFILE
				=> new RelayProblem(RelayProblem::TLS, 502, 'The AI service\'s certificate could not be verified.'),
			default => new RelayProblem(RelayProblem::UNREACHABLE, 502, 'The AI service could not be reached.'),
		};
	}

	/** Nextcloud's proxyexclude list: exact names, `.suffix`, or `*`. */
	private function excluded(string $host): bool {
		$list = $this->config->getSystemValue('proxyexclude', []);
		foreach (is_array($list) ? $list : [] as $pattern) {
			if (!is_string($pattern) || $pattern === '') {
				continue;
			}
			$pattern = strtolower(trim($pattern));
			if ($pattern === '*' || $host === $pattern || str_ends_with($host, str_starts_with($pattern, '.') ? $pattern : '.' . $pattern)) {
				return true;
			}
		}
		return false;
	}

	private static function localRefused(): RelayProblem {
		return new RelayProblem(RelayProblem::LOCAL_REFUSED, 502, 'The AI service\'s address is a local one, which this Nextcloud does not allow. Ask your administrator.');
	}
}
