<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Providers;

use OCA\FadenstackAgent\AppInfo\Application;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * The visible AI line of a message the agent wrote, as Fadenstack's Outlook agent writes it: the first line of the
 * body, then one empty paragraph, then the text. Its words come from the app's translations in the person's Nextcloud
 * language. It names the person; the machine-readable marks never name anyone.
 */
final class AiDisclosure {
	/** The languages whose line counts as already there. */
	public const LANGUAGES = ['en', 'de', 'fr', 'es', 'zh_CN'];
	private const PLACEHOLDER = 'RECORDIDPLACEHOLDER';

	public function __construct(
		private IFactory $l10n,
		private IUserSession $users,
	) {
	}

	/** The app's texts in the person's Nextcloud language: what the approval card's fixed texts are translated with. */
	public function l10n(): IL10N {
		return $this->l10n->get(Application::APP_ID);
	}

	/** The person's display name, trimmed; '' without one. */
	public function name(): string {
		$name = $this->users->getUser()?->getDisplayName() ?? '';
		return trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name) ?? '');
	}

	private static function mailLine(IL10N $l, string $name): string {
		return $name !== '' ? $l->t('This message was drafted with AI on behalf of %s.', [$name]) : $l->t('This message was drafted with AI.');
	}

	/**
	 * Talk's own entries: the same English words, but its Chinese says 消息 (a message), not 邮件 (an e-mail). Their
	 * positional placeholders keep them apart from Mail's in the catalogue; `%1$.0s` prints nothing.
	 */
	private static function talkLine(IL10N $l, string $name): string {
		return $name !== '' ? $l->t('This message was drafted with AI on behalf of %1$s.', [$name]) : $l->t('This message was drafted with AI.%1$.0s', ['']);
	}

	/** The SDK's mark title (HtmlAttributeMarker): its label, a space, the record's id. */
	private static function titleText(IL10N $l, string $recordId): string {
		return $l->t('AI-generated %s', [$recordId]);
	}

	/**
	 * The line in the person's language: with their name when the sender's address is known (always in Talk, which
	 * posts from their own account) and they have one.
	 */
	public function line(bool $senderKnown, bool $talk = false): string {
		$l = $this->l10n->get(Application::APP_ID);
		return $talk ? self::talkLine($l, $this->name()) : self::mailLine($l, $senderKnown ? $this->name() : '');
	}

	/** The title of the element that carries a record's id in HTML, in the person's language. */
	public function title(string $recordId): string {
		return self::titleText($this->l10n->get(Application::APP_ID), $recordId);
	}

	/** Every form of the line that counts: both, in each of the five languages, with the person's name; Talk's too for Talk. */
	public function forms(bool $talk = false): array {
		$name = $this->name();
		$forms = [];
		foreach (self::LANGUAGES as $language) {
			$l = $this->l10n->get(Application::APP_ID, $language);
			$forms[] = self::mailLine($l, '');
			if ($talk) {
				$forms[] = self::talkLine($l, '');
			}
			if ($name !== '') {
				$forms[] = self::mailLine($l, $name);
				if ($talk) {
					$forms[] = self::talkLine($l, $name);
				}
			}
		}
		return array_values(array_unique($forms));
	}

	/** Whether the text holds the line already, in any of the five languages: an exact substring, a no-break space read as a space. */
	public function present(string $text, bool $talk = false): bool {
		$text = self::spaces($text);
		foreach ($this->forms($talk) as $form) {
			if (str_contains($text, self::spaces($form))) {
				return true;
			}
		}
		return false;
	}

	/** The same for an HTML body, by the text a reader sees. */
	public function presentInHtml(string $html): bool {
		return $this->present(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/** Whether HTML carries a mark of ours: a record's id in `data-ai-generated`, or in a title of ours in any of the five languages. */
	public function markedHtml(string $html): bool {
		if (MessageMark::recordIds($html) !== []) {
			return true;
		}
		foreach (self::LANGUAGES as $language) {
			[$prefix, $suffix] = explode(self::PLACEHOLDER, self::titleText($this->l10n->get(Application::APP_ID, $language), self::PLACEHOLDER)) + [1 => ''];
			$pattern = '/\btitle\s*=\s*(["\'])\s*' . preg_quote(htmlspecialchars($prefix, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), '/') . MessageMark::RECORD_ID_TEXT
				. preg_quote(htmlspecialchars($suffix, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), '/') . '\s*\1/iu';
			if (preg_match($pattern, $html) === 1) {
				return true;
			}
		}
		return false;
	}

	public static function plain(string $line, string $text): string {
		return $line . "\n\n" . $text;
	}

	/** The HTML form: the line in italics, then one empty paragraph. */
	public static function html(string $line): string {
		return '<p><i>' . htmlspecialchars($line, ENT_NOQUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . '</i></p><p>&nbsp;</p>';
	}

	private static function spaces(string $text): string {
		return str_replace("\u{00A0}", ' ', $text);
	}
}
