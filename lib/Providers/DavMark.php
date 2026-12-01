<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * The AI mark of a calendar event, task or contact: X-FADENSTACK-AI-GENERATED:TRUE, set by the browser when the agent
 * wrote the entry's free text (its description or note), and next to it X-FADENSTACK-AI-RECORD-ID with the id of the
 * signed provenance record of the entry's hash, which only this server puts in. A title, a date or a phone number alone
 * carries no mark; an edit the browser leaves unmarked keeps a mark an earlier write set.
 */
final class DavMark {
	public const GENERATED = 'X-FADENSTACK-AI-GENERATED';
	public const RECORD = 'X-FADENSTACK-AI-RECORD-ID';
	/** RFC 5545 3.1: lines of at most 75 octets; the browser's builders fold at 74, as here. */
	private const FOLD = 74;

	/**
	 * Whether the server signs this create or edit and puts in a record id: the data carries the flag (TRUE) and no record
	 * id. A record id it carries must be one the current entry already has, unchanged (a kept mark); a client never
	 * writes its own (400).
	 */
	public static function signs(string $data, ?string $current): bool {
		$records = self::values($data, self::RECORD);
		$kept = $current === null ? [] : self::values($current, self::RECORD);
		sort($records);
		sort($kept);
		if ($records !== [] && $records !== $kept) {
			throw new Problem('Only the server adds the AI record id of an entry. Nothing was proposed.', 400);
		}
		$flags = self::values($data, self::GENERATED);
		if (count($flags) > 1) {
			throw new Problem('An entry carries the AI mark once. Nothing was proposed.', 400);
		}
		return $records === [] && $flags !== [] && strtoupper(trim($flags[0])) === 'TRUE';
	}

	/** The data without any record-id property (all of its folded lines); every other byte as it was. */
	public static function withoutRecord(string $data): string {
		return implode('', array_map(static fn (array $group): string => implode('', $group),
			array_filter(self::groups($data), static fn (array $group): bool => self::name($group) !== self::RECORD)));
	}

	/** The record-id property, folded, right after the flag's lines and with the flag's line break. */
	public static function withRecord(string $data, string $recordId): string {
		if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $recordId)) {
			throw new Problem('The signed origin record has an unusable id. Nothing was saved.', 503);
		}
		$out = '';
		$placed = false;
		foreach (self::groups(self::withoutRecord($data)) as $group) {
			$out .= implode('', $group);
			if (!$placed && self::name($group) === self::GENERATED) {
				$last = end($group);
				$break = str_ends_with($last, "\r\n") ? "\r\n" : "\n";
				if (!str_ends_with($last, "\n")) {
					$out .= $break;
				}
				$out .= implode($break, self::fold(self::RECORD . ':' . $recordId)) . $break;
				$placed = true;
			}
		}
		if (!$placed) {
			throw new Problem('The entry lost its AI mark. Nothing was saved.', 400);
		}
		return $out;
	}

	/** @return list<string> physical lines: the first up to FOLD octets, each continuation a space and up to FOLD - 1. */
	private static function fold(string $line): array {
		$lines = [substr($line, 0, self::FOLD)];
		foreach (str_split(substr($line, self::FOLD), self::FOLD - 1) as $rest) {
			if ($rest !== '') {
				$lines[] = ' ' . $rest;
			}
		}
		return $lines;
	}

	/** @return list<string> the unfolded values of a property, wherever it is. */
	private static function values(string $data, string $name): array {
		$values = [];
		foreach (self::groups($data) as $group) {
			if (self::name($group) === $name) {
				$values[] = DavEntries::property(self::unfold($group))['value'] ?? '';
			}
		}
		return $values;
	}

	/** @return list<list<string>> the physical lines (with their breaks) of each logical line. */
	private static function groups(string $data): array {
		$groups = [];
		foreach (preg_split('/(?<=\n)/', $data, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
			if ($groups !== [] && ($line[0] === ' ' || $line[0] === "\t")) {
				$groups[count($groups) - 1][] = $line;
			} else {
				$groups[] = [$line];
			}
		}
		return $groups;
	}

	private static function unfold(array $group): string {
		$text = '';
		foreach ($group as $index => $line) {
			$line = rtrim($line, "\r\n");
			$text .= $index === 0 ? $line : substr($line, 1);
		}
		return $text;
	}

	/** A logical line's property name, without a vCard group prefix. */
	private static function name(array $group): string {
		$head = strtoupper(preg_split('/[;:]/', self::unfold($group), 2)[0]);
		$dot = strrpos($head, '.');
		return $dot === false ? $head : substr($head, $dot + 1);
	}
}
