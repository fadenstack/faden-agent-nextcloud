<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\SharedAi;

/**
 * What an IP address is, for the plain-http rule: this computer (loopback), a local or private network, or the internet.
 * Nextcloud's own IRemoteHostValidator stays the judge of whether a local address may be reached at all.
 */
final class Addresses {
	/** 127.0.0.0/8, ::1 and their IPv4-mapped form. */
	public static function loopback(string $ip): bool {
		$ip = self::unmapped(strtolower($ip));
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			return str_starts_with($ip, '127.');
		}
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && inet_pton($ip) === inet_pton('::1');
	}

	/** Not a public internet address: private, loopback, link-local, shared (100.64/10), reserved or unspecified. */
	public static function local(string $ip): bool {
		$ip = self::unmapped(strtolower($ip));
		if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
			return true;
		}
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return true;
		}
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			$long = ip2long($ip);
			// 100.64.0.0/10 (shared address space) and 198.18.0.0/15 (benchmarking) are not on the internet either.
			return ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000) || ($long & 0xFFFE0000) === ip2long('198.18.0.0');
		}
		$bytes = inet_pton($ip);
		// fc00::/7 unique local, fe80::/10 link-local (PHP's flags cover them on current versions; kept explicit).
		return $bytes === false || (ord($bytes[0]) & 0xFE) === 0xFC || (ord($bytes[0]) === 0xFE && (ord($bytes[1]) & 0xC0) === 0x80);
	}

	/** ::ffff:a.b.c.d as a.b.c.d, so a mapped address is judged as the IPv4 address it is. */
	private static function unmapped(string $ip): string {
		return preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/D', $ip, $m) === 1 ? $m[1] : $ip;
	}
}
