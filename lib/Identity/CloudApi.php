<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Identity;

use OCA\FadenstackAgent\AppInfo\Application;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/** Fixed authenticated agent routes. Never a caller-controlled fetch proxy. */
final class CloudApi {
	public const MAX_RESPONSE_BYTES = 262144;
	/** The Fadenstack console's own words for an agent an organisation turned off (403 agent_disabled, profile enabled=false). */
	public const AGENT_DISABLED = 'Your organisation turned this agent off.';
	private const MAX_REFUSAL_BYTES = 4096;

	public function __construct(
		private Configuration $configuration,
		private IClientService $clients,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function request(#[\SensitiveParameter] string $accessToken, string $route, ?array $payload = null): array {
		$this->configuration->requireEnabled();
		$config = $this->configuration->get();
		$origin = Configuration::origin($config['serverUrl'], $config['development']);
		if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $config['agent'])
			|| !in_array($route, ['profile', 'tools/check', 'provenance/records', 'provenance/anchors', 'provenance/policy', 'provenance/placements'], true) || in_array($route, ['profile', 'provenance/anchors', 'provenance/policy'], true) !== ($payload === null)) {
			throw new Problem('The configured Fadenstack request is invalid.', 503);
		}
		if (!preg_match('/^[A-Za-z0-9._~+\/=\-]{16,8192}$/D', $accessToken)) {
			throw new Problem('Sign in to Fadenstack again.', 401);
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer ' . $accessToken, 'Accept' => 'application/json', 'Cache-Control' => 'no-cache'],
			// Preserve Nextcloud's verified administrator CA bundle.
			'allow_redirects' => false, 'cookies' => false, 'http_errors' => false,
			'nextcloud' => ['allow_local_address' => true],
			'timeout' => 5, 'connect_timeout' => 3, 'read_timeout' => 5, 'stream' => true,
		];
		if ($payload !== null) {
			$options['json'] = $payload;
		}
		try {
			$client = $this->clients->newClient();
			$url = $origin . ($route === 'provenance/anchors' ? '/v1/provenance/anchors' : '/v1/agents/' . rawurlencode($config['agent']) . '/' . $route);
			$response = $payload === null ? $client->get($url, $options) : $client->post($url, $options);
		} catch (\Throwable $error) {
			// Which fixed route failed and how, nothing else: no token, address, body or message (ASVS 5.0 V16.3).
			$this->logger?->warning('Fadenstack server call failed ({route}, {class}).', ['app' => Application::APP_ID, 'route' => $route, 'class' => get_class($error)]);
			throw new Problem('The configured Fadenstack service is unavailable.', 503);
		}
		$body = null;
		try {
			$body = $response->getBody();
			$status = $response->getStatusCode();
			if (in_array($status, [401, 403], true)) {
				if ($status === 403 && self::agentDisabled($body)) {
					throw new Problem(self::AGENT_DISABLED, 403);
				}
				throw new Problem('Sign in to Fadenstack again or check your agent access.', $status);
			}
			if ($status === 409) {
				throw new Problem('The Fadenstack command or policy changed. Review it again.', 409);
			}
			if ($status !== ($route === 'provenance/placements' ? 202 : 200) || !preg_match('/^application\/json(?:\s*;|$)/iD', $response->getHeader('Content-Type'))) {
				throw new Problem('The configured Fadenstack service returned an invalid response.', 503);
			}
			$length = $response->getHeader('Content-Length');
			if ($length !== '' && (!ctype_digit($length) || (float)$length > self::MAX_RESPONSE_BYTES)) {
				throw new Problem('The Fadenstack response is too large or invalid.', 503);
			}
			$raw = is_resource($body) ? stream_get_contents($body, self::MAX_RESPONSE_BYTES + 1) : $body;
			if (!is_string($raw) || strlen($raw) > self::MAX_RESPONSE_BYTES) {
				throw new Problem('The Fadenstack response is too large or invalid.', 503);
			}
			$value = json_decode($raw, $route !== 'provenance/records', 24, JSON_THROW_ON_ERROR);
			if ($value instanceof \stdClass) {
				$value = (array)$value;
			}
			if (!is_array($value)) {
				throw new Problem('The Fadenstack response is invalid.', 503);
			}
			if ($this->configuration->get() !== $config) {
				throw new Problem('The Fadenstack configuration changed. Start a new request.', 409);
			}
			return ['value' => $value, 'origin' => $origin, 'agent' => $config['agent']];
		} catch (Problem $error) {
			throw $error;
		} catch (\Throwable) {
			throw new Problem('The configured Fadenstack service returned an invalid response.', 503);
		} finally {
			if (is_resource($body)) {
				fclose($body);
			}
		}
	}

	/** A bounded read of a 403 body: only the server's own off-switch code changes the message. */
	private static function agentDisabled(mixed $body): bool {
		$raw = is_resource($body) ? stream_get_contents($body, self::MAX_REFUSAL_BYTES) : $body;
		if (!is_string($raw) || strlen($raw) > self::MAX_REFUSAL_BYTES) {
			return false;
		}
		try {
			$value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return false;
		}
		return is_array($value) && is_array($value['error'] ?? null) && ($value['error']['code'] ?? null) === 'agent_disabled';
	}
}
