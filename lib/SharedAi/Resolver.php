<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

/**
 * Resolves the AI service's host once per request. The relay checks every address and then connects to exactly those
 * (curl's resolve list), so a second lookup cannot point elsewhere (DNS rebinding; ASVS 5.0 V12.3).
 */
class Resolver {
	private const MAX = 16;

	/** @return list<string> */
	public function resolve(string $host): array {
		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return [$host];
		}
		// The system resolver (with the hosts file) for IPv4, DNS for IPv6 and further IPv4 addresses.
		$found = @gethostbynamel($host) ?: [];
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		foreach (is_array($records) ? $records : [] as $record) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if (is_string($ip)) {
				$found[] = $ip;
			}
		}
		$valid = array_values(array_unique(array_filter($found, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
		return array_slice($valid, 0, self::MAX);
	}
}
