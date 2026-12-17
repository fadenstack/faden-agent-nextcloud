<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

use OCA\FadenstackAgent\Service\Problem;

/**
 * The AI service's OpenAI base address as the administrator saved it, for example https://ai.example.com/v1. A browser
 * never chooses it: the relay builds every upstream URL from this value and a fixed route (ASVS 5.0 V12.3).
 */
final class Address {
	private function __construct(
		public readonly string $scheme,
		/** Lower case; an IPv6 address keeps its brackets. */
		public readonly string $host,
		public readonly ?int $port,
		/** '' or a path without a trailing slash, such as /v1. */
		public readonly string $path,
	) {
	}

	public static function parse(string $url): self {
		$url = trim($url);
		if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
			throw new Problem('Enter the AI service\'s address, for example https://ai.example.com/v1.', 400);
		}
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['query']) || isset($parts['fragment']) || strpbrk($url, '?#@\\') !== false) {
			throw new Problem('Use an address without a user name, password, query or fragment.', 400);
		}
		$scheme = strtolower($parts['scheme']);
		if (!in_array($scheme, ['http', 'https'], true)) {
			throw new Problem('Use an https address.', 400);
		}
		$host = strtolower($parts['host']);
		if (str_starts_with($host, '[')) {
			if (!str_ends_with($host, ']') || filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
				throw new Problem('The address has an invalid host name.', 400);
			}
		} elseif (strlen($host) > 253 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) !== 1) {
			throw new Problem('The address has an invalid host name.', 400);
		}
		$port = $parts['port'] ?? null;
		if ($port !== null && ($port < 1 || $port > 65535)) {
			throw new Problem('The address has an invalid port.', 400);
		}
		$path = rtrim($parts['path'] ?? '', '/');
		if ($path !== '' && (preg_match('#^(?:/[A-Za-z0-9._~\-]+)+$#D', $path) !== 1 || preg_match('#/\.{1,2}(?:/|$)#', $path) === 1)) {
			throw new Problem('The address has an invalid path.', 400);
		}
		return new self($scheme, $host, $port, $path);
	}

	public function origin(): string {
		return $this->scheme . '://' . $this->host . ($this->port === null ? '' : ':' . $this->port);
	}

	public function base(): string {
		return $this->origin() . $this->path;
	}

	/** A fixed route under the OpenAI base: chat/completions or models. */
	public function route(string $relative): string {
		return $this->base() . '/' . $relative;
	}

	/**
	 * A fixed route at the server's root, as the SDK's endpointRoot finds it: the base's last /v1 and anything after it is
	 * left out (Ollama's api/show and api/ps, vLLM's version). A base without /v1 keeps its path.
	 */
	public function root(string $relative): string {
		$path = $this->path . '/';
		$at = strrpos(strtolower($path), '/v1/');
		return $this->origin() . ($at === false ? $path : substr($path, 0, $at + 1)) . $relative;
	}

	/** The host without IPv6 brackets, as DNS and curl's resolve list take it. */
	public function bareHost(): string {
		return trim($this->host, '[]');
	}

	public function effectivePort(): int {
		return $this->port ?? ($this->scheme === 'https' ? 443 : 80);
	}

	public function https(): bool {
		return $this->scheme === 'https';
	}

	/** A name that means this computer by its spelling alone (RFC 6761 localhost, the loopback literals). */
	public function loopbackName(): bool {
		$host = $this->bareHost();
		return $host === 'localhost' || str_ends_with($host, '.localhost') || Addresses::loopback($host);
	}
}
