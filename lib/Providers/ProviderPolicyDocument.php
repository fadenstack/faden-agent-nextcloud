<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

/**
 * The administrator's `provider_policy` app value: one section per Nextcloud app. Decoding, one section's checks and
 * encoding live here, so the runtime policy, the list of active apps and the settings page apply the same rules.
 * A section is checked only when it is used: a broken section of one app never blocks another app.
 */
final class ProviderPolicyDocument {
	public const SECTIONS = ['calendar', 'tasks', 'contacts', 'tables', 'deck', 'mail', 'talk', 'collectives', 'forms', 'notes', 'bookmarks', 'whiteboard', 'flow', 'windmill', 'n8n', 'agentfile'];
	public const SOURCE_CLASSES = ['standard', 'protected', 'unknown'];
	/** The apps whose section has the administrator's "Allow sending" (`sendEnabled`): the agent can send in them. */
	public const SENDING = ['mail', 'talk'];
	public const MAX_BYTES = 32768;
	public const MAX_COLLECTIONS = 8;

	/**
	 * The whole document, its top level checked.
	 *
	 * @throws \InvalidArgumentException|\JsonException when the value is not a version 1 policy
	 */
	public static function decode(string $raw): array {
		if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
			throw new \InvalidArgumentException();
		}
		$value = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($value) || ($value['version'] ?? null) !== 1 || array_diff(array_keys($value), ['version', ...self::SECTIONS])) {
			throw new \InvalidArgumentException();
		}
		return $value;
	}

	/**
	 * One section, checked: `enabled`, `collections` (1 to 8 distinct path segments when enabled), `sourceClass`,
	 * `writesEnabled`, `sendEnabled` (default false; it means something only for the apps in SENDING, Mail and Talk).
	 *
	 * @throws \InvalidArgumentException|\OCA\FadenstackAgent\Service\Problem when the section is not valid
	 */
	public static function section(mixed $config): array {
		if (!is_array($config) || !is_bool($config['enabled'] ?? null) || array_diff(array_keys($config), ['enabled', 'collections', 'sourceClass', 'writesEnabled', 'sendEnabled'])) {
			throw new \InvalidArgumentException();
		}
		$collections = $config['collections'] ?? null;
		if (!is_array($collections) || !array_is_list($collections) || (!$collections && $config['enabled']) || count($collections) > self::MAX_COLLECTIONS
			|| count(array_unique($collections, SORT_REGULAR)) !== count($collections)) {
			throw new \InvalidArgumentException();
		}
		foreach ($collections as $collection) {
			if (!is_string($collection)) {
				throw new \InvalidArgumentException();
			}
			NativeRequest::segment($collection);
		}
		$sourceClass = $config['sourceClass'] ?? 'unknown';
		if (!in_array($sourceClass, self::SOURCE_CLASSES, true)) {
			throw new \InvalidArgumentException();
		}
		foreach (['writesEnabled', 'sendEnabled'] as $switch) {
			if (isset($config[$switch]) && !is_bool($config[$switch])) {
				throw new \InvalidArgumentException();
			}
		}
		return ['enabled' => $config['enabled'], 'collections' => $collections, 'sourceClass' => $sourceClass, 'writesEnabled' => $config['writesEnabled'] ?? false,
			'sendEnabled' => $config['sendEnabled'] ?? false];
	}

	/** Encodes and decodes again, so nothing is stored that the runtime would refuse. */
	public static function encode(array $document): string {
		$raw = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		self::decode($raw);
		return $raw;
	}
}
