<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;
use OCP\IL10N;

/**
 * The AI line and marks of the Mail and Talk messages the agent writes, decided server-side before the approval
 * card is shown, so the card shows what is saved or sent. Talk's line does not depend on the client. Mail's line and
 * marks follow the edit kind the browser decides (communicationEditKind.ts): a person who changes their own browser
 * could declare an exempt kind for their own mail, which crosses no privilege boundary.
 *
 * - Mail: the line only for AI-written text (marked edit kinds) that reaches anyone outside the organisation; the
 *   flag (Mail's X-AI-Generated header) and a signed record for marked kinds, its id in the HTML part.
 * - Talk: the line on every message the agent writes; a signed record for marked kinds, its id as Talk's referenceId.
 */
final class CommunicationMarks {
	/** The app's bound for a Talk message, the line included. */
	public const TALK_MAX = 4000;

	public function __construct(
		private AiDisclosure $disclosure,
		private OrganisationDomains $domains,
		private MessageMark $marks,
	) {
	}

	/** The person's language, for the fixed texts of the approval card. The data in the rows is never translated. */
	public function l10n(): IL10N {
		return $this->disclosure->l10n();
	}

	public function sign(string $text, string $kind, #[\SensitiveParameter] string $token): array {
		return $this->marks->sign($text, $kind, $token);
	}

	private static function known(string $sender): bool {
		return filter_var($sender, FILTER_VALIDATE_EMAIL) !== false;
	}

	/** Whether a persisted draft is AI-written: Mail's AI flag, a mark of ours, or the line. */
	public function aiWritten(?string $plain, ?string $html, bool $flagged): bool {
		return $flagged || ($html !== null && ($this->disclosure->markedHtml($html) || $this->disclosure->presentInHtml($html)))
			|| ($plain !== null && $this->disclosure->present($plain));
	}

	/**
	 * A draft body the agent writes. `$sign` returns the signed record of the text (at proposal) or the one already
	 * signed (when the approved plan is checked again). An exempt edit (a correction, a translation) of a draft that
	 * was AI-written gets no new record, but stays flagged and keeps the line rule.
	 *
	 * @param list<string> $recipients To, Cc and Bcc addresses
	 * @param \Closure(string, string): ?array $sign
	 */
	public function draft(string $sender, array $recipients, string $text, string $kind, \Closure $sign, bool $aiBefore = false): array {
		$marked = MessageMark::marked($kind);
		$ai = $marked || $aiBefore;
		$needed = $ai && $this->domains->lineNeeded($recipients, $sender);
		$present = $needed && $this->disclosure->present($text);
		$line = $needed && !$present ? $this->disclosure->line(self::known($sender)) : null;
		$plain = $line === null ? $text : AiDisclosure::plain($line, $text);
		if (strlen($plain) > MailHtml::MAX_BYTES) {
			throw new Problem('The body with its AI line exceeds 64 KiB. Shorten it. Nothing was saved or sent.', 413);
		}
		$l = $this->l10n();
		$mark = $marked ? $sign($text, $kind) : null;
		if ($marked && !is_string($mark['id'] ?? null)) {
			throw new Problem('A signed AI record could not be obtained. Nothing was saved or sent.', 503);
		}
		$html = $mark === null ? null
			: MailHtml::part(($line === null ? '' : AiDisclosure::html($line)) . MessageMark::wrap(MailHtml::fromText($text), $mark['id'], $this->disclosure->title($mark['id'])));
		return ['bodyPlain' => $plain, 'bodyHtml' => $html, 'isHtml' => $html !== null, 'isAiGenerated' => $ai, 'mark' => $mark,
			'display' => [
				['label' => $l->t('AI line'), 'after' => $line !== null ? $l->t('First line of the body: %s', [$line])
					: ($present ? $l->t('Already in the body.') : ($ai ? $l->t('Not needed: every recipient is inside your organisation.') : $l->t('None: %s text is exempt.', [$kind])))],
				$mark === null && $aiBefore ? ['label' => $l->t('AI marks'), 'after' => $l->t('Edit kind %s: no new record. The draft was AI-written, so X-AI-Generated: 1 (Mail\'s AI flag) stays.', [$kind])]
					: $this->marksField($kind, $mark, $l->t('Edit kind %1$s. X-AI-Generated: 1 (Mail\'s AI flag). Signed AI record %2$s in the HTML part.', [$kind, $mark['id'] ?? ''])),
			]];
	}

	/**
	 * A persisted draft the agent sends. It counts as AI-written when it carries Mail's AI flag, a mark of ours or the
	 * line; then the line is checked again for the final recipients and put in when it is needed and missing.
	 *
	 * @param list<string> $recipients To, Cc and Bcc addresses
	 */
	public function send(string $sender, array $recipients, ?string $plain, ?string $html, bool $flagged): array {
		$ai = $this->aiWritten($plain, $html, $flagged);
		$needed = $ai && $this->domains->lineNeeded($recipients, $sender);
		$line = $needed ? $this->disclosure->line(self::known($sender)) : null;
		$added = false;
		if ($line !== null && $plain !== null && !$this->disclosure->present($plain)) {
			$plain = AiDisclosure::plain($line, $plain);
			$added = true;
		}
		if ($line !== null && $html !== null && !$this->disclosure->presentInHtml($html)) {
			$html = MailHtml::part(MailHtml::prepend($html, AiDisclosure::html($line)));
			$added = true;
		}
		if ($plain !== null && strlen($plain) > MailHtml::MAX_BYTES) {
			throw new Problem('The body with its AI line exceeds 64 KiB. Shorten it. Nothing was sent.', 413);
		}
		$l = $this->l10n();
		$ids = $html === null ? [] : MessageMark::recordIds($html);
		return ['bodyPlain' => $plain, 'bodyHtml' => $html, 'isAiGenerated' => $ai,
			'display' => [
				['label' => $l->t('AI line'), 'after' => !$ai ? $l->t('None: the draft carries no AI mark.')
					: ($added ? $l->t('Added before sending, because a recipient is outside your organisation or unknown: %s', [$line])
						: ($needed ? $l->t('Already in the body.') : $l->t('Not needed: every recipient is inside your organisation.')))],
				['label' => $l->t('AI marks'), 'after' => !$ai ? $l->t('None.')
					: ($ids ? $l->t('X-AI-Generated: 1 (Mail\'s AI flag). Signed AI record %s in the HTML part.', [implode(', ', $ids)]) : $l->t('X-AI-Generated: 1 (Mail\'s AI flag).'))],
			]];
	}

	/**
	 * A Talk message the agent writes: the line on every message (owner's rule), the record for marked kinds.
	 *
	 * @param \Closure(string, string): ?array $sign
	 */
	public function talk(string $text, string $kind, \Closure $sign): array {
		$present = $this->disclosure->present($text, true);
		$line = $present ? null : $this->disclosure->line(true, true);
		$message = $line === null ? $text : AiDisclosure::plain($line, $text);
		if (mb_strlen($message, 'UTF-8') > self::TALK_MAX) {
			throw new Problem('With its AI line the Talk message exceeds 4000 characters. Shorten it. Nothing was sent.', 413);
		}
		$l = $this->l10n();
		$mark = MessageMark::marked($kind) ? $sign($text, $kind) : null;
		if (MessageMark::marked($kind) && !is_string($mark['id'] ?? null)) {
			throw new Problem('A signed AI record could not be obtained. Nothing was sent.', 503);
		}
		return ['message' => $message, 'mark' => $mark,
			'display' => [
				['label' => $l->t('AI line'), 'after' => $line !== null ? $l->t('First line of the message: %s', [$line]) : $l->t('Already in the message.')],
				$this->marksField($kind, $mark, $l->t('Edit kind %1$s. Signed AI record %2$s as the message\'s Talk reference (faden-%2$s).', [$kind, $mark['id'] ?? ''])),
			]];
	}

	/** The AI marks row: `$marked` is the whole sentence for a marked kind, `$kind` the edit kind as data. */
	private function marksField(string $kind, ?array $mark, string $marked): array {
		$l = $this->l10n();
		return ['label' => $l->t('AI marks'), 'after' => $mark === null ? $l->t('None: edit kind %s is exempt.', [$kind]) : $marked];
	}
}
