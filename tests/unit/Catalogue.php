<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/** The app's catalogue l10n/<language>.json as Nextcloud's PHP L10N reads it: the translation, else the English text, then vsprintf. */
final class CatalogueL10N implements IL10N {
	private array $translations = [];

	public function __construct(
		private string $language,
	) {
		$file = __DIR__ . '/../../l10n/' . $language . '.json';
		if (is_file($file)) {
			$this->translations = json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['translations'];
		}
	}

	public function t(string $text, $parameters = []): string {
		return vsprintf($this->translations[$text] ?? $text, is_array($parameters) ? $parameters : [$parameters]);
	}

	public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string {
		return vsprintf($count === 1 ? $text_singular : $text_plural, $parameters);
	}

	public function l(string $type, $data, array $options = []) {
		return false;
	}

	public function getLanguageCode(): string {
		return $this->language;
	}

	public function getLocaleCode(): string {
		return $this->language;
	}
}

/** Translations from the app's catalogues in the person's language, and a signed-in person with a display name. */
trait Catalogue {
	private function l10nFactory(string $language = 'en'): IFactory {
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturnCallback(static fn ($app, $lang = null) => new CatalogueL10N($lang ?? $language));
		return $factory;
	}

	private function person(string $displayName = 'Zoë Example', string $uid = 'alice'): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($displayName);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}
}
