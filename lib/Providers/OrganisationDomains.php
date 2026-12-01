<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\AppInfo\Application;
use OCP\IConfig;

/**
 * Whether a mail goes only to people inside the organisation. Inside are the administrator's `organisation_domains`
 * (a JSON array of strings) and the sender's own domain, with their subdomains. A recipient whose domain cannot be
 * read counts as outside, and so does a mail with no recipients yet.
 */
final class OrganisationDomains {
	public const KEY = 'organisation_domains';
	private const MAX_BYTES = 65536;
	private const MAX_DOMAINS = 1000;

	public function __construct(
		private IConfig $config,
	) {
	}

	/** The administrator's inside domains, normalised; none for a missing or malformed value. */
	public function configured(): array {
		$raw = $this->config->getAppValue(Application::APP_ID, self::KEY, '');
		if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
			return [];
		}
		try {
			$value = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			return [];
		}
		$domains = [];
		foreach (array_slice($value, 0, self::MAX_DOMAINS) as $entry) {
			$domain = is_string($entry) ? self::normalise($entry) : '';
			if ($domain !== '') {
				$domains[] = $domain;
			}
		}
		return array_values(array_unique($domains));
	}

	/** Trimmed, without a leading "@" or ".", in lower case. */
	public static function normalise(string $domain): string {
		$domain = trim($domain);
		if (str_starts_with($domain, '@') || str_starts_with($domain, '.')) {
			$domain = substr($domain, 1);
		}
		return mb_strtolower($domain, 'UTF-8');
	}

	/**
	 * The text after the last "@", trimmed of ">" and spaces, in lower case. Null when it is not a domain: not longer
	 * than 2 characters, no "." after its first character, or white space in it.
	 */
	public static function domainOf(string $address): ?string {
		$at = strrpos($address, '@');
		if ($at === false) {
			return null;
		}
		$domain = mb_strtolower(trim(substr($address, $at + 1), "> \t\n\r\0\x0B"), 'UTF-8');
		if (mb_strlen($domain, 'UTF-8') <= 2 || strpos($domain, '.', 1) === false || preg_match('/\s/u', $domain) !== 0) {
			return null;
		}
		return $domain;
	}

	/** The domain equals an inside domain or ends with "." and one. */
	public static function inside(string $domain, array $insideDomains): bool {
		foreach ($insideDomains as $inside) {
			if ($inside !== '' && ($domain === $inside || str_ends_with($domain, '.' . $inside))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a mail from `$sender` (the Mail account's address) to `$recipients` (To, Cc and Bcc) needs the AI line:
	 * there are no recipients, an address cannot be read, or anyone is outside.
	 */
	public function lineNeeded(array $recipients, string $sender): bool {
		if ($recipients === []) {
			return true;
		}
		$inside = $this->configured();
		$own = self::domainOf($sender);
		if ($own !== null) {
			$inside[] = $own;
		}
		foreach ($recipients as $address) {
			$domain = is_string($address) ? self::domainOf($address) : null;
			if ($domain === null || !self::inside($domain, $inside)) {
				return true;
			}
		}
		return false;
	}
}
