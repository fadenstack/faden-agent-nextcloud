<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

require_once __DIR__ . '/Catalogue.php';

use OCA\FadenstackAgent\Controller\ConfigController;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Listener\UserDeletedListener;
use OCA\FadenstackAgent\Providers\ProviderPolicyDocument;
use OCA\FadenstackAgent\Providers\StructuredTickets;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\DataErasure;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\SendForMe;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\Lock\ILockingProvider;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

// As in DataErasureTest: OCP's unused quote() default references DBAL constants the stubs do not ship.
interface SendForMeConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/** "Send for me (preview)": the administrator's "Allow sending", the person's own setting, its routes and its erasure. */
final class SendForMeTest extends TestCase {
	use Catalogue;

	private array $values = [];
	private array $preferences = [];

	private function config(array $values = []): IConfig {
		$this->values = $values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn ($app, $key, $default = '') => $this->values[$key] ?? $default);
		$config->method('setAppValue')->willReturnCallback(function ($app, $key, $value): void {
			$this->values[$key] = $value;
		});
		$config->method('getUserValue')->willReturnCallback(fn ($uid, $app, $key, $default = '') => $this->preferences[$uid][$app][$key] ?? $default);
		$config->method('setUserValue')->willReturnCallback(function ($uid, $app, $key, $value): void {
			$this->preferences[$uid][$app][$key] = $value;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($uid, $app, $key): void {
			unset($this->preferences[$uid][$app][$key]);
		});
		return $config;
	}

	/** The agent set up, Mail and Talk on with "propose changes"; `$send` per app: its "Allow sending". */
	private function allowing(array $send): array {
		$section = static fn (string $collection, bool $sendEnabled) => ['enabled' => true, 'collections' => [$collection], 'sourceClass' => 'standard', 'writesEnabled' => true, 'sendEnabled' => $sendEnabled];
		return ['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', 'agent' => 'agent', 'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1',
			'provider_policy' => json_encode(['version' => 1, 'mail' => $section('personal', $send['mail'] ?? false), 'talk' => $section('personal', $send['talk'] ?? false)])];
	}

	private function sendForMe(IConfig $config, bool $appsEnabled = true, string $mail = '5.13.6', string $talk = '25.0.9'): SendForMe {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn($appsEnabled);
		$apps->method('getAppVersion')->willReturnCallback(static fn (string $app) => $app === 'mail' ? $mail : $talk);
		return new SendForMe($config, new Configuration($config), $this->person(), $apps, $this->l10nFactory());
	}

	private function controller(SendForMe $sendForMe, IConfig $config): ConfigController {
		return new ConfigController('fadenstack_agent', $this->createMock(IRequest::class), new Configuration($config), $this->createMock(FileService::class), $sendForMe);
	}

	public function testAllowSendingIsKeptOnlyWithProposeChangesAndOnlyForMailAndTalk(): void {
		$configuration = new Configuration($this->config());
		$app = static fn (bool $writes, bool $send, string $collection = 'personal') => ['enabled' => true, 'writesEnabled' => $writes, 'sendEnabled' => $send, 'collections' => [$collection], 'sourceClass' => 'standard'];
		$saved = $configuration->saveProviders(['mail' => $app(false, true), 'talk' => $app(true, true), 'calendar' => $app(true, true)], []);
		$document = ProviderPolicyDocument::decode($this->values['provider_policy']);
		self::assertFalse($document['mail']['sendEnabled'], 'No sending without "propose changes".');
		self::assertTrue($document['talk']['sendEnabled']);
		self::assertArrayNotHasKey('sendEnabled', $document['calendar'], 'Only Mail and Talk send.');
		self::assertFalse($saved['apps']['mail']['sendEnabled']);
		self::assertTrue($saved['apps']['talk']['sendEnabled']);
		self::assertArrayNotHasKey('sendEnabled', $saved['apps']['calendar']);

		// Off by default, and off again with the app off.
		self::assertFalse((new Configuration($this->config()))->providers()['apps']['talk']['sendEnabled']);
		$configuration->saveProviders(['talk' => ['enabled' => false, 'writesEnabled' => true, 'sendEnabled' => true, 'collections' => [], 'sourceClass' => 'standard']], []);
		self::assertFalse(ProviderPolicyDocument::decode($this->values['provider_policy'])['talk']['sendEnabled']);
	}

	public function testAllowSendingMustBeASwitch(): void {
		try {
			(new Configuration($this->config()))->saveProviders(['mail' => ['enabled' => true, 'writesEnabled' => true, 'sendEnabled' => 'yes', 'collections' => ['personal'], 'sourceClass' => 'standard']], []);
			self::fail('The save must be refused.');
		} catch (Problem $e) {
			self::assertSame(400, $e->status);
		}
		self::assertArrayNotHasKey('provider_policy', $this->values);
	}

	public function testTheSettingIsAvailableOnlyWhenTheAdministratorAllowsSending(): void {
		self::assertSame(['available' => false, 'on' => false, 'mail' => false, 'talk' => false], $this->sendForMe($this->config())->state());
		self::assertSame(['available' => true, 'on' => false, 'mail' => false, 'talk' => true], $this->sendForMe($this->config($this->allowing(['talk' => true])))->state());
		// "Propose changes" off, the write switch off, or Talk not enabled for the person: not available.
		$values = $this->allowing(['talk' => true]);
		self::assertFalse($this->sendForMe($this->config(['provider_writes_enabled' => '0'] + $values))->state()['available']);
		self::assertFalse($this->sendForMe($this->config($values), false)->state()['available']);
		self::assertFalse($this->sendForMe($this->config($values), mail: '5.14.0', talk: '26.0.0')->state()['available'], 'no switch for versions the agent does not support');
		$policy = json_decode($values['provider_policy'], true);
		$policy['talk']['writesEnabled'] = false;
		self::assertFalse($this->sendForMe($this->config(['provider_policy' => json_encode($policy)] + $values))->state()['available']);
		// The agent not set up.
		self::assertFalse($this->sendForMe($this->config(['integration_enabled' => '0'] + $values))->state()['available']);
	}

	public function testTurningItOnKeepsTheTimeAndTheTextVersionAndTurningItOffDeletesIt(): void {
		$config = $this->config($this->allowing(['mail' => true]));
		$controller = $this->controller($this->sendForMe($config), $config);
		$before = time();
		$response = $controller->saveSendForMe(true);
		self::assertSame(200, $response->getStatus());
		self::assertSame(['available' => true, 'on' => true, 'mail' => true, 'talk' => false], $response->getData());
		$stored = json_decode($this->preferences['alice']['fadenstack_agent']['send_for_me'], true, 4, JSON_THROW_ON_ERROR);
		self::assertSame(['on', 'at', 'text'], array_keys($stored));
		self::assertTrue($stored['on']);
		self::assertSame('send-for-me-1', $stored['text']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $stored['at'], 'ISO 8601, UTC.');
		self::assertGreaterThanOrEqual($before, strtotime($stored['at']));
		self::assertLessThanOrEqual(time(), strtotime($stored['at']));
		self::assertTrue($controller->sendForMe()->getData()['on']);

		$response = $controller->saveSendForMe(false);
		self::assertFalse($response->getData()['on']);
		self::assertSame([], $this->preferences['alice']['fadenstack_agent'], 'Nothing is kept while it is off.');
	}

	public function testItCannotBeTurnedOnWithoutTheAdministratorsSwitchOrWithAnythingButTrueOrFalse(): void {
		$config = $this->config($this->allowing([]));
		$controller = $this->controller($this->sendForMe($config), $config);
		self::assertSame(403, $controller->saveSendForMe(true)->getStatus());
		foreach (['true', 1, null] as $value) {
			self::assertSame(400, $controller->saveSendForMe($value)->getStatus());
		}
		self::assertSame([], $this->preferences);
		// Turning it off always works, and keeps nothing.
		self::assertSame(200, $controller->saveSendForMe(false)->getStatus());
	}

	public function testOnlyAStoredRecordCountsAsOn(): void {
		$config = $this->config();
		$sendForMe = $this->sendForMe($config);
		foreach (['', '1', 'true', '{"on":false,"at":"2026-12-01T09:00:00Z","text":"send-for-me-1"}', '{"on":true}', '{not json',
			// A choice made under an older text counts as off: the person sees the new text and turns it on again.
			'{"on":true,"at":"2026-12-01T09:00:00Z","text":"send-for-me-0"}'] as $value) {
			$this->preferences['alice']['fadenstack_agent']['send_for_me'] = $value;
			self::assertFalse($sendForMe->on('alice'), $value);
		}
		$this->preferences['alice']['fadenstack_agent']['send_for_me'] = '{"on":true,"at":"2026-12-01T09:00:00Z","text":"send-for-me-1"}';
		self::assertTrue($sendForMe->on('alice'));
		self::assertFalse($sendForMe->on('bob'), 'Each person decides for themselves.');
	}

	public function testThePersonsRoutesNeedNoAdministratorButKeepTheCsrfCheck(): void {
		foreach (['sendForMe', 'saveSendForMe'] as $method) {
			$reflection = new \ReflectionMethod(ConfigController::class, $method);
			self::assertCount(1, $reflection->getAttributes(NoAdminRequired::class), $method);
			self::assertCount(0, $reflection->getAttributes(NoCSRFRequired::class), $method);
		}
		$routes = require __DIR__ . '/../../appinfo/routes.php';
		$ours = array_values(array_filter($routes['routes'], static fn ($route) => $route['url'] === '/settings/send-for-me'));
		self::assertSame([['config#sendForMe', 'GET'], ['config#saveSendForMe', 'PUT']], array_map(static fn ($route) => [$route['name'], $route['verb']], $ours));
	}

	public function testDeletingTheAccountErasesTheChoiceEvenBeforeTheTablesExist(): void {
		$config = $this->config();
		$this->preferences['alice']['fadenstack_agent']['send_for_me'] = '{"on":true,"at":"2026-12-01T09:00:00Z","text":"send-for-me-1"}';
		$this->preferences['bob']['fadenstack_agent']['send_for_me'] = '{"on":true,"at":"2026-12-01T09:00:00Z","text":"send-for-me-1"}';
		$db = $this->getMockBuilder(SendForMeConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$db->method('tableExists')->willReturn(false);
		$erasure = new DataErasure($db, new SqlJournalStore($db), new StructuredTickets($db, $this->createMock(ILockingProvider::class)), $config);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		(new UserDeletedListener($erasure, $this->createMock(LoggerInterface::class), $this->createMock(IJobList::class)))->handle(new UserDeletedEvent($user));
		self::assertArrayNotHasKey('send_for_me', $this->preferences['alice']['fadenstack_agent']);
		self::assertArrayHasKey('send_for_me', $this->preferences['bob']['fadenstack_agent']);
	}

	public function testTheNewTextsAreInEveryCatalogueAndGermanIsComplianceWording(): void {
		$texts = [
			'Allow sending',
			'The agent may send a mail or post a Talk message for people who turn on Send for me in their panel. Each message still waits for their Allow.',
			'Send for me (preview)',
			'Let the agent send mail and Talk messages for me',
			'When you turn this on, the agent can send a mail or post a Talk message in your name. Each one still waits for your Allow and shows who will receive it. Once sent, it cannot be called back. This is a preview and can make mistakes: read each message before you allow it. You can turn this off at any time.',
			'Send for me (preview). Once sent, the message cannot be called back.',
			'Sending is off. The draft is saved in Mail; send it there yourself, or turn on Send for me in the settings.',
			'Sending is off. Post the message in Talk yourself, or turn on Send for me in the settings.',
		];
		foreach (['de', 'es', 'fr', 'zh_CN'] as $language) {
			$l = new CatalogueL10N($language);
			foreach ($texts as $text) {
				self::assertNotSame($text, $l->t($text), $language . ': ' . $text);
			}
		}
		$de = new CatalogueL10N('de');
		self::assertSame('Für mich senden (Vorschau)', $de->t('Send for me (preview)'));
		self::assertSame('Den Agenten E-Mails und Talk-Nachrichten für mich senden lassen', $de->t('Let the agent send mail and Talk messages for me'));
		self::assertSame('Wenn Sie das einschalten, kann der Agent in Ihrem Namen eine E-Mail senden oder eine Talk-Nachricht schreiben. Jede wartet weiter auf Ihr Erlauben und zeigt, wer sie erhält. Gesendet lässt sie sich nicht zurückholen. Dies ist eine Vorschau und kann Fehler machen: Lesen Sie jede Nachricht, bevor Sie sie erlauben. Sie können das jederzeit ausschalten.', $de->t($texts[4]));
		self::assertSame('Für mich senden (Vorschau). Einmal gesendet, lässt sich die Nachricht nicht zurückholen.', $de->t($texts[5]));
		self::assertSame('Senden ist aus. Der Entwurf liegt in Mail; senden Sie ihn dort selbst, oder schalten Sie „Für mich senden“ in den Einstellungen ein.', $de->t($texts[6]));
		self::assertSame('Senden erlauben', $de->t('Allow sending'));
		// Compliance's rules: no "consent", no responsibility, no agreement.
		foreach (['de', 'es', 'fr', 'zh_CN'] as $language) {
			$l = new CatalogueL10N($language);
			$all = implode(' ', array_map(static fn ($text) => $l->t($text), $texts)) . ' ' . implode(' ', $texts);
			self::assertDoesNotMatchRegularExpression('/consent|Einwilligung|responsib|verantwortlich|agreement|Vereinbarung|consentement|consentimiento|同意/iu', $all, $language);
		}
	}
}
