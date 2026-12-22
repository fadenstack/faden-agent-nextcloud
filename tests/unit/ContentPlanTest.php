<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ContentAuthority;
use OCA\FadenstackAgent\Providers\ContentPlan;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentPlanTest extends TestCase {
	/** A content read against a synthetic app that answers `$reply($path)`. */
	private function plan(callable $reply): ContentPlan {
		$scope = ['revision' => 'content-lists', 'sources' => [['kind' => 'user-files']], 'destinations' => [],
			'tools' => ScopePolicy::CONTENT_TOOLS, 'sourceClasses' => ['standard'], 'downstreamPolicy' => 'unverified',
			'destinationAudiences' => [], 'movements' => [], 'classificationDefault' => 'standard'];
		$policy = ['version' => 1, 'collectives' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['4'], 'sourceClass' => 'standard'],
			'bookmarks' => ['enabled' => true, 'writesEnabled' => false, 'collections' => ['personal'], 'sourceClass' => 'standard']];
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode($policy), 'scope_policy' => json_encode($scope)];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn ($key, $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.test' : $default);
		$config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$config->method('getSystemValue')->willReturnCallback(static fn ($key, $default = '') => $default);
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('current-native-session');
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Cookie' ? 'session=synthetic-only' : 'synthetic-csrf');
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$client->method('request')->willReturnCallback(function ($method, $url) use ($reply) {
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			// An app's route comes through index.php (NativeApiBridge::entry).
			$response->method('getBody')->willReturn(json_encode($reply(preg_replace('~^/index\.php(?=/apps/)~', '', substr($url, strlen('https://cloud.test'))))));
			$response->method('getHeader')->willReturn('');
			return $response;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturnCallback(static fn ($app) => ['collectives' => '4.7.1', 'bookmarks' => '17.0.0'][$app]);
		$root = $this->createMock(IRootFolder::class);
		$configuration = new Configuration($config);
		$files = new ScopePolicy($config, $root, $users, $this->createMock(IManager::class));
		$policies = new ProviderPolicy($config, $configuration, $files, $users);
		return new ContentPlan(new ContentAuthority(new NativeApiBridge($config, $clients, $request, $session, $users), $policies, $apps, $users, $config,
			$this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $root, $files), $configuration);
	}

	public static function pageCounts(): array {
		return ['none' => [0, 0, true], 'the limit' => [100, 100, true], 'one more' => [101, 100, false], 'many' => [300, 100, false], 'very many' => [3000, 100, false]];
	}

	/** A long list is answered in part, never refused, with Calendar's shape. */
	#[DataProvider('pageCounts')]
	public function testTheTitlesOfALargeCollectiveAreAnsweredInPart(int $count, int $shown, bool $complete): void {
		$ocs = static fn (mixed $data): array => ['ocs' => ['meta' => ['status' => 'ok', 'statuscode' => 200], 'data' => $data]];
		$pages = $count ? array_map(static fn (int $i): array => ['id' => $i, 'parentId' => 0, 'title' => 'Page ' . $i, 'timestamp' => 1797800000 + $i, 'size' => 10,
			'fileName' => 'Page ' . $i . '.md', 'filePath' => ''], range(1, $count)) : [];
		$answer = $this->plan(static fn (string $path): array => match ($path) {
			'/ocs/v2.php/apps/collectives/api/v1.0/collectives' => $ocs(['collectives' => [['id' => 4, 'name' => 'Team', 'canEdit' => true, 'level' => 9,
				'trashTimestamp' => null, 'isPageShare' => false]]]),
			'/ocs/v2.php/apps/collectives/api/v1.0/collectives/4/pages' => $ocs(['pages' => $pages]),
		})->read('collectives', ['collectiveId' => 4]);
		self::assertCount($shown, $answer['pages']);
		self::assertSame($complete, $answer['complete']);
		self::assertSame(0, $answer['withheld']);
		self::assertSame($complete ? null : 'The collective has more pages than the 100 shown, which are the ones changed last. Search the titles with query.', $answer['note']);
	}

	public static function addressesWithCredentials(): array {
		return [
			'two slashes' => ['https://u:p@example.org/x', 'https://example.org/x'],
			'no slash' => ['https:u:p@example.org/x', 'https:example.org/x'],
			'one slash' => ['https:/u:p@example.org/x', 'https:/example.org/x'],
			'backslashes' => ['https:\\\\u:p@example.org/x', 'https:\\\\example.org/x'],
			'three slashes' => ['https:///u:p@example.org', 'https:///example.org'],
			'upper case' => ['HTTPS://U:P@example.org', 'HTTPS://example.org'],
			'several @' => ['https://a@b:c@example.org/x', 'https://example.org/x'],
			'an @ in the path stays' => ['https://example.org/a@b', 'https://example.org/a@b'],
			'an @ in the query stays' => ['https://example.org?to=a@b', 'https://example.org?to=a@b'],
			'inside a longer text' => ['See https://u:p@example.org/x and ftp://v:q@example.net here.', 'See https://example.org/x and ftp://example.net here.'],
			'in brackets' => ['Login (https://u:p@example.org)', 'Login (https://example.org)'],
			'no address' => ['Write to alice@example.org', 'Write to alice@example.org'],
			'empty' => ['', ''],
		];
	}

	/** The user name and password leave every address in a text: scheme, any slashes or backslashes, up to the last @. */
	#[DataProvider('addressesWithCredentials')]
	public function testEveryAddressLosesItsUserNameAndPassword(string $text, string $clean): void {
		self::assertSame($clean, ContentPlan::withoutCredentials($text));
	}

	public function testCanonicalRootUrlIsBoundBeforeApproval(): void {
		self::assertSame('https://example.invalid/', ContentPlan::bookmarkUrl('https://example.invalid'));
		self::assertSame('https://example.invalid/a?q=1#part', ContentPlan::bookmarkUrl('https://example.invalid/a?q=1#part'));
	}
	public function testAmbiguousAndCredentialBearingUrlsCannotMergeAnotherBookmark(): void {
		foreach (['https://user:password@example.invalid/', 'http://127.0.0.1/', 'http://[::1]/', 'https://example.invalid:443/', 'https://Example.invalid/', 'https://example.invalid/a/../b', 'https://example.invalid/a/%2e%2e/b', 'https://example.invalid/a\\b', 'https://example.invalid/a b', 'https://example.invalid/%zz', 'https://example.invalid/a{b}'] as $url) {
			try {
				ContentPlan::bookmarkUrl($url);
				self::fail('Accepted an ambiguous URL.');
			} catch (Problem $error) {
				self::assertSame(400, $error->status);
			}
		}
	}
}
