<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Service;

use OCA\FadenstackAgent\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * "Send for me (preview)": the person's own setting in the panel. The agent may send a mail or post a Talk message only
 * when the administrator's "Allow sending" for that app is on as well; each message still waits for the person's
 * Allow on its card. The choice is kept as a user preference only while it is on: that it is on, since when (UTC) and
 * which version of the setting's text the person saw. Turning it off deletes it; deleting the account erases it
 * (DataErasure), and so does disabling or removing the app.
 */
final class SendForMe {
	public const KEY = 'send_for_me';
	/**
	 * The version of the text shown with the switch. Raise it only for a material change (what the agent can send, to
	 * whom, what the person must check, or the risks the text states): a choice made under an older version then counts
	 * as off, and the person sees the new text and turns it on again. A wording or typo fix keeps the version.
	 */
	public const TEXT = 'send-for-me-1';
	/** The Nextcloud app behind each sending section. */
	private const APPS = ['mail' => 'mail', 'talk' => 'spreed'];

	public function __construct(
		private IConfig $config,
		private Configuration $configuration,
		private IUserSession $users,
		private IAppManager $apps,
		private IFactory $l10n,
	) {
	}

	/** Whether the person turned it on under the current text: a stored record of this setting and this version. */
	public function on(string $uid): bool {
		$raw = $this->config->getUserValue($uid, Application::APP_ID, self::KEY, '');
		if ($raw === '') {
			return false;
		}
		try {
			$value = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return false;
		}
		return is_array($value) && ($value['on'] ?? null) === true && is_string($value['at'] ?? null) && ($value['text'] ?? null) === self::TEXT;
	}

	/**
	 * Whether the administrator allows sending in this app for the signed-in person: the agent set up and on, the
	 * app active with "propose changes" and "Allow sending" on, and the Nextcloud app enabled for them.
	 */
	public function allowed(string $provider): bool {
		$user = $this->users->getUser();
		$setup = $this->configuration->get();
		return $user !== null && isset(self::APPS[$provider]) && $setup['enabled'] && $setup['agent'] !== '' && $setup['serverUrl'] !== ''
			&& $this->configuration->sendingAllowed($provider) && $this->apps->isEnabledForUser(self::APPS[$provider], $user);
	}

	/** What the panel needs: `available` (the settings item shows), `on`, and the apps the administrator allows. */
	public function state(): array {
		$uid = $this->users->getUser()?->getUID();
		$mail = $this->allowed('mail');
		$talk = $this->allowed('talk');
		return ['available' => $mail || $talk, 'on' => $uid !== null && $this->on($uid), 'mail' => $mail, 'talk' => $talk];
	}

	/** Turning it on keeps who, when and the text version; turning it off deletes the value. */
	public function set(bool $on): array {
		$uid = $this->users->getUser()?->getUID() ?? throw new Problem('Sign in to Nextcloud.', 401);
		if (!$on) {
			$this->config->deleteUserValue($uid, Application::APP_ID, self::KEY);
			return $this->state();
		}
		if (!$this->allowed('mail') && !$this->allowed('talk')) {
			throw new Problem('The administrator has not allowed sending.', 403);
		}
		$this->config->setUserValue($uid, Application::APP_ID, self::KEY,
			json_encode(['on' => true, 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'text' => self::TEXT], JSON_THROW_ON_ERROR));
		return $this->state();
	}

	/** Both switches for one app's policy (ProviderPolicy::communication): the administrator's and the person's. */
	public function open(array $policy): bool {
		return ($policy['sendEnabled'] ?? false) === true && is_string($policy['actor'] ?? null) && $this->on($policy['actor']);
	}

	/**
	 * Refuses a send without both switches, in the person's language. Mail: the draft stays in Mail. Talk: the agent
	 * does not offer the tool then, so this answers only a send that was offered before the setting was turned off.
	 */
	public function assert(array $policy, string $provider): void {
		if (!$this->open($policy)) {
			$l = $this->l10n->get(Application::APP_ID);
			throw new Problem($provider === 'mail'
				? $l->t('Sending is off. The draft is saved in Mail; send it there yourself, or turn on Send for me in the settings.')
				: $l->t('Sending is off. Post the message in Talk yourself, or turn on Send for me in the settings.'), 403);
		}
	}
}
