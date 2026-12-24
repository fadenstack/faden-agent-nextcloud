<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

require_once __DIR__ . '/SharedAiFakes.php';

use OCA\FadenstackAgent\Controller\ConfigController;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\FileService;
use OCA\FadenstackAgent\Service\SendForMe;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/** The own AI settings route: the integration is not turned on without a model, and a refused save stores nothing. */
final class SharedAiSwitchTest extends TestCase {
	private const ADDRESS = 'https://ai.example.com/v1';
	private const REFUSED = 'Choose a model before you turn on the integration.';
	private SharedAiFakes $store;
	private Settings $settings;
	private ConfigController $controller;

	protected function setUp(): void {
		$this->store = new SharedAiFakes();
		$this->settings = new Settings($this->store->appConfig($this), SharedAiFakes::crypto($this));
		// The route does not use "Send for me".
		$this->controller = new ConfigController('fadenstack_agent', $this->createMock(IRequest::class), new Configuration($this->store->config($this)),
			$this->createMock(FileService::class), (new \ReflectionClass(SendForMe::class))->newInstanceWithoutConstructor(), $this->settings);
	}

	/** @return array{0: int, 1: array} */
	private function save(array $fields): array {
		$response = $this->controller->saveSharedAi(...$fields);
		return [$response->getStatus(), $response->getData()];
	}

	/** Every field, as the settings page (SharedAiSettings.vue) sends them. */
	private function page(array $more = []): array {
		return ['mode' => 'shared', 'enabled' => false, 'url' => self::ADDRESS, 'model' => '', 'kind' => 'vllm', 'parallel' => 3, 'local' => false, 'plainHttp' => false, ...$more];
	}

	public function testAFirstSaveWithTheIntegrationOffNeedsNoModel(): void {
		[$status, $view] = $this->save($this->page());
		self::assertSame(200, $status);
		self::assertSame(self::ADDRESS, $this->store->values[Settings::URL_KEY]);
		self::assertSame('', $view['model']);
		self::assertFalse($view['enabled']);
	}

	public function testTheIntegrationIsNotTurnedOnWithoutAModelAndNothingIsStored(): void {
		$this->save($this->page(['key' => 'first-key-1234567890']));
		$before = $this->store->values;
		[$status, $data] = $this->save($this->page(['enabled' => true, 'url' => 'https://other.example.com/v1', 'kind' => 'ollama', 'key' => 'second-example-key-1234567890']));
		self::assertSame(400, $status);
		self::assertSame(['message' => self::REFUSED], $data);
		self::assertSame($before, $this->store->values, 'Address, model, kind, key and switch stay as they were.');
	}

	public function testOnAFreshInstallationTheRefusalStoresNothingEither(): void {
		[$status, $data] = $this->save($this->page(['enabled' => true]));
		self::assertSame(400, $status);
		self::assertSame(['message' => self::REFUSED], $data);
		self::assertSame([], $this->store->values);
	}

	public function testAnEmptyModelIsRefusedWhileTheIntegrationIsOnAndTheSwitchIsNotSent(): void {
		$this->save($this->page(['enabled' => true, 'model' => 'qwen3:4b']));
		$before = $this->store->values;
		[$status, $data] = $this->save(['model' => '']);
		self::assertSame(400, $status);
		self::assertSame(['message' => self::REFUSED], $data);
		self::assertSame($before, $this->store->values);
	}

	public function testServerModeIsNotTouched(): void {
		[$status, $view] = $this->save(['mode' => 'server', 'enabled' => true]);
		self::assertSame(200, $status);
		self::assertSame('server', $view['mode']);
		self::assertTrue($view['enabled']);
	}

	public function testASavedOwnAiSetupSavesUnchangedAndKeepsItsCheck(): void {
		// As version 0.2.0 leaves it: own AI, the integration on, a model and a check result.
		$this->settings->save(['mode' => 'shared', 'url' => self::ADDRESS, 'model' => 'qwen3:4b', 'kind' => 'vllm']);
		$this->store->values['integration_enabled'] = '1';
		$this->settings->storeCheck(['contextLength' => 32768, 'tools' => true]);
		$shown = $this->settings->adminView();
		[$status, $view] = $this->save($this->page(['enabled' => true, 'model' => 'qwen3:4b']));
		self::assertSame(200, $status);
		self::assertSame([...$shown, 'enabled' => true], $view);
		self::assertSame(['contextLength' => 32768, 'tools' => true], $view['check']);
	}
}
