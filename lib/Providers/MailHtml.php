<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\Service\Problem;

/**
 * The HTML part of a Mail message the agent writes. Mail 5.13.1 rewrites an HTML body when it builds the MIME part
 * (MimeMessage::buildMessagePart with Html\Parser): it wraps a fragment in a document and reserialises it with
 * DOMDocument. The approved HTML is that native form, so the draft, the outbox entry and the sent copy read back
 * byte for byte as approved.
 */
final class MailHtml {
	/** MailMime's bound for a body that is read back. */
	public const MAX_BYTES = 65536;

	/** Plain text as paragraphs: a blank line parts them, a line break is `<br>`. */
	public static function fromText(string $text): string {
		$html = '';
		foreach (preg_split('/\n{2,}/', str_replace(["\r\n", "\r"], "\n", $text)) ?: [''] as $paragraph) {
			$html .= '<p>' . str_replace("\n", '<br>', htmlspecialchars($paragraph, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
		}
		return $html;
	}

	/** What Mail makes of `$html` in the MIME part, as MailMime reads it back. */
	public static function native(string $html): string {
		$source = mb_strpos($html, '<html') === false
			? '<!DOCTYPE html><html><meta http-equiv="content-type" content="text/html; charset=UTF-8"><body>' . PHP_EOL . $html . PHP_EOL . '</body>'
			: ' ' . $html;
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$document->loadHTML($source, LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		$result = $document->saveHTML();
		return MailMime::text($result === false ? '' : $result);
	}

	/** The native form of `$html`, refused unless Mail keeps it as it is (its next rewrite changes nothing) and it fits. */
	public static function part(string $html): string {
		$part = self::native($html);
		if ($part === '' || self::native($part) !== $part) {
			throw new Problem('Mail would change this HTML body. Edit it in the native Mail editor. Nothing was saved or sent.', 422);
		}
		if (strlen($part) > self::MAX_BYTES) {
			throw new Problem('The HTML body with its AI marks exceeds 64 KiB. Shorten it. Nothing was saved or sent.', 413);
		}
		return $part;
	}

	/** `$fragment` at the start of the body of an HTML document (or of a fragment). */
	public static function prepend(string $document, string $fragment): string {
		if (preg_match('/<body\b[^>]*>/i', $document, $match, PREG_OFFSET_CAPTURE) === 1) {
			$at = $match[0][1] + strlen($match[0][0]);
			return substr($document, 0, $at) . $fragment . substr($document, $at);
		}
		return $fragment . $document;
	}
}
