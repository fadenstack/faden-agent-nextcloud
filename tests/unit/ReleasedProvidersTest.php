<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests;

use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Providers\ProviderPolicyDocument;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;

/** The released apps work with the administrator's switches alone; every other app still needs the development option. */
class ReleasedProvidersTest extends TestCase {
	private array $values = [];

	private function config(array $values): IConfig {
		$this->values = $values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn ($app, $key, $default = '') => $this->values[$key] ?? $default);
		$config->method('setAppValue')->willReturnCallback(function ($app, $key, $value): void {
			$this->values[$key] = $value;
		});
		return $config;
	}

	private static function policy(array $sections): string {
		return json_encode(['version' => 1, ...$sections], JSON_THROW_ON_ERROR);
	}

	private static function on(array $collections = ['personal'], bool $writes = false): array {
		return ['enabled' => true, 'collections' => $collections, 'sourceClass' => 'standard', 'writesEnabled' => $writes];
	}

	public function testAReleasedAppNeedsNoDevelopmentOptionButAnyOtherAppDoes(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1']));
		self::assertTrue($configuration->providerAvailable('calendar'));
		self::assertTrue($configuration->providerReadsEnabled('calendar'));
		self::assertTrue($configuration->providerWritesEnabled('contacts'));
		self::assertFalse($configuration->providerAvailable('whiteboard'));
		self::assertFalse($configuration->providerReadsEnabled('whiteboard'));
		self::assertFalse($configuration->providerWritesEnabled('windmill'));

		$development = new Configuration($this->config(['development' => '1', 'provider_reads_enabled' => '1']));
		self::assertTrue($development->providerReadsEnabled('whiteboard'));
	}

	public function testTheReadAndWriteSwitchesStayOffByDefault(): void {
		$configuration = new Configuration($this->config([]));
		self::assertFalse($configuration->providerReadsEnabled('calendar'));
		self::assertFalse($configuration->providerWritesEnabled('calendar'));
		self::assertSame([], $configuration->providerSections());
		self::assertSame(['enabled' => false, 'writesEnabled' => false, 'collections' => [], 'sourceClass' => 'standard'], $configuration->providers()['apps']['calendar']);
	}

	public function testNotesIsReadWithoutTheDevelopmentOptionAndItsChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('notes'));
		self::assertSame(['enabled' => false, 'writesEnabled' => false, 'collections' => [], 'sourceClass' => 'standard'], $configuration->providers()['apps']['notes']);
		$configuration->saveProviders(['notes' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['notes']);
		self::assertSame('1', $this->values['provider_reads_enabled']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testDeckIsReadWithoutTheDevelopmentOptionAndItsChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('deck'));
		$configuration->saveProviders(['deck' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal', '7'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal', '7'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['deck']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testBookmarksAreReadWithoutTheDevelopmentOptionAndTheirChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('bookmarks'));
		$configuration->saveProviders(['bookmarks' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['bookmarks']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testTablesAreReadWithoutTheDevelopmentOptionAndTheirChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('tables'));
		$configuration->saveProviders(['tables' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal', '12'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal', '12'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['tables']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testCollectivesAreReadWithoutTheDevelopmentOptionAndTheirChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('collectives'));
		$configuration->saveProviders(['collectives' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal', '5'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal', '5'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['collectives']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testFormsAreReadWithoutTheDevelopmentOptionAndTheirChangesStayOff(): void {
		$configuration = new Configuration($this->config(['development' => '0', 'provider_reads_enabled' => '1']));
		self::assertTrue($configuration->providerReadsEnabled('forms'));
		$configuration->saveProviders(['forms' => ['enabled' => true, 'writesEnabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard']], []);
		self::assertSame(['enabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard', 'writesEnabled' => false], ProviderPolicyDocument::decode($this->values['provider_policy'])['forms']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public function testThePageKnowsWhichAppsTheAgentOnlyReads(): void {
		self::assertSame(ProviderPolicy::READ_ONLY, (new Configuration($this->config([])))->providers()['readOnly']);
	}

	public function testOnlyTurnedOnAndAvailableAppsAreActive(): void {
		$values = ['provider_reads_enabled' => '1', 'provider_policy' => self::policy([
			'calendar' => self::on(), 'contacts' => ['enabled' => false, 'collections' => [], 'sourceClass' => 'standard'],
			'whiteboard' => self::on(['personal']), 'tasks' => ['enabled' => true, 'collections' => []],
		])];
		self::assertSame(['calendar'], (new Configuration($this->config($values)))->providerSections(), 'an invalid tasks section is skipped, whiteboard needs development');
		self::assertSame(['calendar', 'whiteboard'], (new Configuration($this->config(['development' => '1', ...$values])))->providerSections());
	}

	public function testSavingKeepsDevelopmentOnlySectionsAndSetsTheSwitches(): void {
		$whiteboard = self::on(['personal'], true);
		$configuration = new Configuration($this->config(['provider_policy' => self::policy(['whiteboard' => $whiteboard])]));
		$saved = $configuration->saveProviders([
			'calendar' => ['enabled' => true, 'writesEnabled' => true, 'collections' => [' personal ', 'personal', ''], 'sourceClass' => 'standard'],
			'mail' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'protected'],
		], ['@Example.ORG', ' .sub.example.com', 'example.org']);
		$document = ProviderPolicyDocument::decode($this->values['provider_policy']);
		self::assertSame($whiteboard, $document['whiteboard']);
		self::assertSame(['enabled' => true, 'collections' => ['personal'], 'sourceClass' => 'standard', 'writesEnabled' => true], $document['calendar']);
		self::assertFalse($document['mail']['writesEnabled']);
		self::assertSame('1', $this->values['provider_reads_enabled']);
		self::assertSame('1', $this->values['provider_writes_enabled']);
		self::assertSame(['example.org', 'sub.example.com'], $saved['organisationDomains']);
		self::assertSame(['personal'], $saved['apps']['calendar']['collections']);
	}

	public function testWritesCannotStayOnForAnAppThatIsOff(): void {
		$configuration = new Configuration($this->config([]));
		$configuration->saveProviders(['calendar' => ['enabled' => false, 'writesEnabled' => true, 'collections' => [], 'sourceClass' => 'standard']], []);
		self::assertFalse(ProviderPolicyDocument::decode($this->values['provider_policy'])['calendar']['writesEnabled']);
		self::assertSame('0', $this->values['provider_reads_enabled']);
		self::assertSame('0', $this->values['provider_writes_enabled']);
	}

	public static function invalidSaves(): array {
		return [
			'a development-only app' => [['whiteboard' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'standard']], []],
			'on without a collection' => [['calendar' => ['enabled' => true, 'writesEnabled' => false, 'collections' => [], 'sourceClass' => 'standard']], []],
			'a path in a collection' => [['contacts' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['../x'], 'sourceClass' => 'standard']], []],
			'a mail account by name' => [['mail' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['work'], 'sourceClass' => 'standard']], []],
			'a Bookmarks collection other than personal' => [['bookmarks' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['work'], 'sourceClass' => 'standard']], []],
			'a Forms collection other than personal' => [['forms' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['7'], 'sourceClass' => 'standard']], []],
			'a collective by name' => [['collectives' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['handbook'], 'sourceClass' => 'standard']], []],
			'a Tables table by name' => [['tables' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['suppliers'], 'sourceClass' => 'standard']], []],
			'a Deck board by name' => [['deck' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['launch'], 'sourceClass' => 'standard']], []],
			'a Notes collection other than personal' => [['notes' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['work'], 'sourceClass' => 'standard']], []],
			'an unknown data class' => [['talk' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'unknown']], []],
			'nine collections' => [['calendar' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'], 'sourceClass' => 'standard']], []],
			'a domain with a space' => [[], ['example .org']],
			'an address instead of a domain' => [[], ['someone@example.org']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidSaves')]
	public function testInvalidSettingsAreRefusedAndNothingIsSaved(array $apps, array $domains): void {
		$configuration = new Configuration($this->config([]));
		try {
			$configuration->saveProviders($apps, $domains);
			self::fail('The save must be refused.');
		} catch (Problem $e) {
			self::assertSame(400, $e->status);
		}
		self::assertArrayNotHasKey('provider_policy', $this->values);
	}

	public function testAnUnreadableSavedPolicyIsNotOverwritten(): void {
		$configuration = new Configuration($this->config(['provider_policy' => '{"version":2}']));
		self::assertFalse($configuration->providers()['policyValid']);
		try {
			$configuration->saveProviders(['calendar' => ['enabled' => false, 'writesEnabled' => false, 'collections' => [], 'sourceClass' => 'standard']], []);
			self::fail('The save must be refused.');
		} catch (Problem $e) {
			self::assertSame(409, $e->status);
		}
		self::assertSame('{"version":2}', $this->values['provider_policy']);
	}

	public function testTheMarksOnFilesCannotBeTurnedOff(): void {
		$values = ['file_provenance_enabled' => '0', 'provider_reads_enabled' => '1', 'provider_policy' => self::policy(['calendar' => self::on()])];
		self::assertTrue((new Configuration($this->config($values)))->fileProvenanceEnabled());
		self::assertTrue((new Configuration($this->config(['development' => '1', ...$values])))->fileProvenanceEnabled(), 'not even with the development option');
	}

	private function policies(array $sections): ProviderPolicy {
		$config = $this->config(['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', 'agent' => 'test', 'development' => '1',
			'provider_reads_enabled' => '1', 'provider_writes_enabled' => '1', 'provider_policy' => self::policy($sections)]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('synthetic-owner');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		return new ProviderPolicy($config, new Configuration($config), new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
	}

	public static function readOnlyApps(): array {
		return [
			'tables' => ['structured', 'tables', '5'], 'deck' => ['structured', 'deck', '5'],
			'collectives' => ['content', 'collectives', '5'], 'forms' => ['content', 'forms', '7'],
			'notes' => ['content', 'notes', 'personal'], 'bookmarks' => ['content', 'bookmarks', 'personal'],
			'whiteboard' => ['workflow', 'whiteboard', 'personal'], 'flow' => ['workflow', 'flow', 'personal'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('readOnlyApps')]
	public function testTheDevelopmentOptionOpensOnlyReadsForAppsThatWouldWriteWithoutAMark(string $kind, string $app, string $collection): void {
		self::assertSame(['tables', 'deck', 'collectives', 'forms', 'notes', 'bookmarks', 'whiteboard', 'flow'], ProviderPolicy::READ_ONLY);
		$policies = $this->policies([$app => self::on([$collection], true), 'calendar' => self::on(['personal'], true), 'windmill' => self::on(['engine-test'], true)]);
		$policy = $policies->{$kind}($app);
		self::assertSame([$collection], $policy['collections'], 'reads stay');
		self::assertFalse($policy['writesEnabled'], 'writes stay refused whatever the administrator sets');
		self::assertTrue($policies->calendar()['writesEnabled'], 'a released app keeps its writes');
		self::assertTrue($policies->engine('windmill')['writesEnabled'], 'workflow drafts carry a signed AI origin');
	}

	private function scopeTools(array $values): array {
		$config = $this->config(['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', ...$values]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('synthetic-owner');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		return (new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)))
			->getPolicy('synthetic-owner', 'https://cloud.example.test')['tools'];
	}

	public function testTheDefaultScopeOffersTheToolsOfTheAppsTurnedOn(): void {
		$tools = $this->scopeTools(['provider_reads_enabled' => '1', 'provider_policy' => self::policy(['tasks' => self::on(), 'whiteboard' => self::on(['personal']), 'deck' => self::on(['personal'])])]);
		self::assertContains('nc_tasks_read', $tools);
		self::assertContains('nc_calendar_list', $tools, 'Tasks finds its lists with the calendar list');
		self::assertNotContains('nc_calendar_read', $tools);
		self::assertNotContains('nc_whiteboard_read', $tools, 'whiteboard is development-only');
		self::assertContains('nc_deck_read', $tools);
		self::assertSame(ScopePolicy::FILE_TOOLS, array_values(array_intersect($tools, ScopePolicy::FILE_TOOLS)));
	}

	public function testAConfiguredScopeKeepsOnlyTheActiveReleasedAppsTools(): void {
		$scope = json_encode(['revision' => 'released-1', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => [...ScopePolicy::FILE_TOOLS, ...ScopePolicy::DAV_TOOLS, ...ScopePolicy::COMMUNICATION_TOOLS, ...ScopePolicy::STRUCTURED_TOOLS],
			'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified', 'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard'], JSON_THROW_ON_ERROR);
		$tools = $this->scopeTools(['scope_policy' => $scope, 'provider_reads_enabled' => '1', 'provider_policy' => self::policy(['contacts' => self::on(['contacts']), 'mail' => self::on(), 'tables' => self::on(['3'])])]);
		// The scope lists every tool of an app turned on; the write switch and the app's capabilities narrow them later.
		self::assertSame(['nc_contacts_list', 'nc_contacts_find', 'nc_contacts_read', 'nc_contacts_create', 'nc_contacts_patch', 'nc_contacts_delete',
			'nc_mail_read', 'nc_mail_save_draft', 'nc_mail_send_draft', 'nc_tables_read', 'nc_tables_add_column', 'nc_tables_add_row', 'nc_tables_update_row', 'nc_tables_delete_row'],
			array_values(array_filter($tools, static fn ($tool) => ScopePolicy::providerSection($tool) !== null)));
	}

	public function testToolsMapToTheirApps(): void {
		self::assertSame('n8n', ScopePolicy::providerSection('nc_n8n_execute'));
		self::assertSame('calendar', ScopePolicy::providerSection('nc_calendar_list'));
		self::assertNull(ScopePolicy::providerSection('nc_read_file'));
		self::assertNull(ScopePolicy::providerSection('nc_actions_undo'));
	}
}
