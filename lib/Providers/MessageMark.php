<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\FileProvenance;
use OCA\FadenstackAgent\Service\Problem;

/**
 * The machine-readable marks of a Mail or Talk message the agent wrote: a signed provenance record of the text's
 * hash (EngineProvenance::signContent: only the digest leaves Nextcloud, the anchors are pinned and the signature is
 * verified), whose id the message carries. Marks never name anyone. Exempt edit kinds get none.
 */
final class MessageMark {
	public const MEDIA_TYPE = 'text/plain';
	/** The SDK's edit kinds (`EDIT_KINDS` of @fadenstack/client). */
	public const EDIT_KINDS = ['generated', 'rewritten', 'summarised', 'translated', 'corrected', 'formatted', 'extracted'];
	/** Marked by default (`MARKED_EDIT_KINDS`); the others are exempt (`DEFAULT_EXEMPT_EDIT_KINDS`). */
	public const MARKED = ['generated', 'rewritten', 'summarised'];
	/** The attribute of the SDK's HtmlAttributeMarker. */
	public const ATTRIBUTE = 'data-ai-generated';
	public const RECORD_ID_TEXT = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
	private const RECORD_ID = '/^' . self::RECORD_ID_TEXT . '$/iD';

	public function __construct(
		private EngineProvenance $signer,
	) {
	}

	/** The edit kind the device decided; `generated` when none was sent. */
	public static function kind(mixed $value): string {
		if ($value === null) {
			return 'generated';
		}
		if (!is_string($value) || !in_array($value, self::EDIT_KINDS, true)) {
			throw new Problem('Use a supported edit kind.', 400);
		}
		return $value;
	}

	public static function marked(string $kind): bool {
		return in_array($kind, self::MARKED, true);
	}

	/**
	 * Signs a record of the agent's text (normalised as provenance/v1 hashes text). The token is request-local and
	 * never stored; the record holds no content and no names.
	 *
	 * @return array{id: string, editKind: string, record: string}
	 */
	public function sign(string $text, string $kind, #[\SensitiveParameter] string $token): array {
		if (!self::marked($kind)) {
			throw new Problem('Exempt text is not marked.', 400);
		}
		if ($token === '') {
			throw new Problem('Sign in to Fadenstack again before the agent prepares this message.', 401);
		}
		try {
			$signed = $this->signer->signContent(self::MEDIA_TYPE, FileProvenance::normalizeText($text), $kind, $token);
		} catch (Problem $error) {
			if ($error->status === 503) {
				throw new Problem('A signed AI record could not be obtained. Nothing was saved or sent.', 503);
			}
			throw $error;
		}
		$id = $signed['record']->id;
		if (preg_match(self::RECORD_ID, $id) !== 1) {
			throw new Problem('A signed AI record could not be obtained. Nothing was saved or sent.', 503);
		}
		return ['id' => strtolower($id), 'editKind' => $kind, 'record' => EngineJson::encode(['contract' => 'provenance/v1', ...$signed])];
	}

	/**
	 * HTML wrapped as the SDK's HtmlAttributeMarker wraps it: one paragraph gets a `span` inside it, several blocks a
	 * `div`, with `data-ai-generated` (the record's id) and a `title` (the label, a space, the id).
	 */
	public static function wrap(string $html, string $recordId, string $title): string {
		$attributes = self::ATTRIBUTE . '="' . self::attribute($recordId) . '" title="' . self::attribute($title) . '"';
		if (preg_match('/^<p>((?:(?!<\/?p[\s>]|<(?:div|ul|ol|li|table|h[1-6]|blockquote|pre)\b).)*)<\/p>$/isD', $html, $m) === 1) {
			return '<p><span ' . $attributes . '>' . $m[1] . '</span></p>';
		}
		return '<div ' . $attributes . '>' . $html . '</div>';
	}

	/** The record ids that `data-ai-generated` attributes name in HTML. */
	public static function recordIds(string $html): array {
		preg_match_all('/\b' . self::ATTRIBUTE . '\s*=\s*(["\'])\s*(' . self::RECORD_ID_TEXT . ')\s*\1/i', $html, $matches);
		return array_values(array_unique(array_map('strtolower', $matches[2])));
	}

	/** Talk's referenceId: the record's id when there is one, else the proposal's; unique per message either way. */
	public static function reference(?array $mark, string $proposalId): string {
		return 'faden-' . ($mark['id'] ?? $proposalId);
	}

	private static function attribute(string $value): string {
		return str_replace('"', '&quot;', htmlspecialchars($value, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
	}
}
