<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * An app's answer reaches the AI only as named fields. A field that is not named is
 * dropped, so a new field of a new app version never reaches the AI. A named field that is missing or has another type
 * is refused, in every version. Dates are given in UTC.
 *
 * A spec maps each output name to a type, optionally with the app's own name after "@": `'changed' => 'utc@modified'`.
 * Types: int, id (an integer, also sent as digits), string, bool, scalar, strings (a list of texts), utc (seconds or a date
 * with an offset), url (an address without user name and password); `['list', spec]` and `['object', spec]` nest. A "?"
 * before the type allows a missing field or null. A date of 0, below 0 or out of range is null, with or without "?", so
 * one odd entry does not stop a list.
 *
 * ASVS 5.0 V15.3.1: only the fields a tool needs leave the server. ASVS 5.0 V2.2.1 (the structure of external data is checked against an allow list).
 */
final class NativeFields {
	/** Never named: e-mail addresses, user IDs, share tokens, internal paths, form answers and their number, member lists. */
	/** The last second of the year 9999: later dates are out of range. */
	private const LAST_SECOND = 253402300799;
	private const NEVER = ['email', 'emailaddress', 'sharetoken', 'token', 'uid', 'userid', 'primarykey', 'internalpath', 'password',
		'submissions', 'submissioncount', 'shares', 'users', 'acl', 'participant'];

	/** @return array<string, mixed> */
	public static function pick(mixed $answer, array $spec): array {
		if (!is_array($answer) || (array_is_list($answer) && $answer !== [])) {
			throw self::unexpected();
		}
		$result = [];
		foreach ($spec as $name => $type) {
			[$type, $source] = is_array($type) ? [$type, $type[2] ?? $name] : [...explode('@', $type, 2), $name];
			if (is_string($type) && str_contains((string)$source, '@')) {
				throw new \LogicException('Use one "@" per field.');
			}
			foreach ([$name, $source] as $field) {
				if (in_array(strtolower((string)$field), self::NEVER, true)) {
					throw new \LogicException('This field never goes to the AI.');
				}
			}
			$result[$name] = self::value($answer[$source] ?? null, $type);
		}
		return $result;
	}

	/** @return list<array<string, mixed>> */
	public static function list(mixed $answer, array $spec): array {
		if (!is_array($answer) || !array_is_list($answer)) {
			throw self::unexpected();
		}
		return array_map(static fn ($item) => self::pick($item, $spec), $answer);
	}

	public static function unexpected(): Problem {
		return new Problem('The app answered in an unexpected shape.', 503);
	}

	private static function value(mixed $value, string|array $type): mixed {
		$kind = is_array($type) ? $type[0] : $type;
		$optional = str_starts_with($kind, '?');
		$kind = ltrim($kind, '?');
		if ($value === null) {
			return $optional ? null : throw self::unexpected();
		}
		return match ($kind) {
			'int' => is_int($value) ? $value : throw self::unexpected(),
			'id' => is_int($value) || (is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value)) ? (int)$value : throw self::unexpected(),
			'string' => is_string($value) ? $value : throw self::unexpected(),
			'bool' => is_bool($value) ? $value : throw self::unexpected(),
			'scalar' => is_scalar($value) ? $value : throw self::unexpected(),
			'strings' => is_array($value) && array_is_list($value) && array_filter($value, 'is_string') === $value ? $value : throw self::unexpected(),
			'utc' => self::utc($value),
			// The user part ends at the last '@' before the first '/', '?' or '#': a password may hold an '@' too.
			'url' => is_string($value) ? (string)preg_replace('~^([a-z][a-z0-9+.-]*://)[^/?#]*@~i', '$1', $value) : throw self::unexpected(),
			'list' => self::list($value, $type[1]),
			'object' => self::pick($value, $type[1]),
			default => throw new \LogicException('Unknown field type.'),
		};
	}

	/** A date in seconds or with an offset, in UTC; null when it is 0, below 0, after the year 9999 or does not exist. */
	private static function utc(mixed $value): ?string {
		if (is_int($value)) {
			return $value > 0 && $value <= self::LAST_SECOND ? gmdate('Y-m-d\TH:i:s\Z', $value) : null;
		}
		if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
			foreach ([\DateTimeInterface::RFC3339_EXTENDED, \DateTimeInterface::ATOM] as $format) {
				$date = \DateTimeImmutable::createFromFormat($format, $value);
				$errors = \DateTimeImmutable::getLastErrors();
				if ($date !== false && ($errors === false || $errors['warning_count'] + $errors['error_count'] === 0)) {
					$seconds = $date->getTimestamp();
					return $seconds > 0 && $seconds <= self::LAST_SECOND ? $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : null;
				}
			}
			return null;
		}
		throw self::unexpected();
	}
}
