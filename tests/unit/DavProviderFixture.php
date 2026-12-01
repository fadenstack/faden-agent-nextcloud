<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\History\AccessResolverRegistry;
use OCA\FadenstackAgent\History\JournalCipher;
use OCA\FadenstackAgent\History\JournalService;
use OCA\FadenstackAgent\History\SqlJournalStore;
use OCA\FadenstackAgent\Providers\CalendarProvider;
use OCA\FadenstackAgent\Providers\ContactsProvider;
use OCA\FadenstackAgent\Providers\DavProvenance;
use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\ProviderAuthority;
use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Providers\TasksProvider;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\Share\IManager;

// Avoid loading native DBAL constants for an unused OCP quote() default.
interface DavFixtureConnection extends IDBConnection {
	public function quote($input, $type = null);
}

/**
 * A Calendar, Tasks or Contacts provider over a scripted native DAV server: every request is recorded, and the answer
 * comes from the test's callback (method, path, body) => [status, body, etag]. The journal's database is never used.
 */
trait DavProviderFixture {
	/** @var list<array{method: string, path: string, body: string}> */
	private array $requests = [];
	private array $sessionState = [];

	private function provider(string $kind, callable $native, ?DavProvenance $provenance = null): CalendarProvider|TasksProvider|ContactsProvider {
		$providers = ['version' => 1];
		foreach (['calendar', 'tasks', 'contacts'] as $provider) {
			$providers[$provider] = ['enabled' => true, 'writesEnabled' => true, 'collections' => ['work'], 'sourceClass' => 'standard'];
		}
		$settings = ['integration_enabled' => '1', 'development' => '1', 'provider_reads_enabled' => '1',
			'provider_writes_enabled' => '1', 'server_url' => 'https://cloud.test', 'agent' => 'test',
			'provider_policy' => json_encode($providers)];
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturn('https://cloud.test');
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session');
		$session->method('get')->willReturnCallback(fn ($key) => $this->sessionState[$key] ?? null);
		$session->method('set')->willReturnCallback(function ($key, $value): void {
			$this->sessionState[$key] = $value;
		});
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => match ($name) {
			'Cookie' => 'native_session=fixture-only', 'requesttoken' => 'native-csrf', default => '',
		});
		$client = $this->createMock(IClient::class);
		$client->method('request')->willReturnCallback(function (string $method, string $url, array $options) use ($native): IResponse {
			$path = substr($url, strlen('https://cloud.test'));
			$this->requests[] = ['method' => $method, 'path' => $path, 'body' => $options['body'] ?? ''];
			[$status, $body, $etag] = $native($method, $path, $options['body'] ?? '') + [200, '', ''];
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getBody')->willReturn($body);
			$response->method('getHeader')->willReturnCallback(static fn ($key) => match ($key) {
				'ETag' => $etag, 'Content-Type' => 'application/xml', default => '',
			});
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$configuration = new Configuration($config);
		$policy = new ProviderPolicy($config, $configuration,
			new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)), $users);
		$bridge = new NativeApiBridge($config, $clients, $request, $session, $users);
		$db = $this->getMockBuilder(DavFixtureConnection::class)->disableAutoReturnValueGeneration()->getMock();
		$db->expects(self::never())->method('getQueryBuilder');
		$journal = new JournalService(new SqlJournalStore($db), new JournalCipher($this->createMock(ICrypto::class)), new AccessResolverRegistry());
		$type = match ($kind) {
			'calendar' => CalendarProvider::class, 'tasks' => TasksProvider::class, 'contacts' => ContactsProvider::class
		};
		return new $type($bridge, $policy, $configuration, $session, $users, $journal, new ProviderAuthority($bridge, $policy),
			$provenance ?? $this->createMock(DavProvenance::class));
	}

	/** @param list<array{0: string, 1: string, 2?: string}> $objects [href, data, etag] */
	private static function multistatus(array $objects, string $dataElement = 'c:calendar-data', string $namespace = 'urn:ietf:params:xml:ns:caldav'): string {
		$xml = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="' . $namespace . '">';
		foreach ($objects as $index => $object) {
			$xml .= '<d:response><d:href>' . htmlspecialchars($object[0], ENT_XML1) . '</d:href><d:propstat><d:prop><d:getetag>"' . ($object[2] ?? 'etag-' . $index)
				. '"</d:getetag><' . $dataElement . '>' . htmlspecialchars($object[1], ENT_XML1) . '</' . $dataElement . '></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
		}
		return $xml . '</d:multistatus>';
	}

	private static function event(string $uid, string $start, string $extra = ''): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:$start\r\nSUMMARY:Event $uid\r\n{$extra}END:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	private static function task(string $uid, string $extra = ''): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:$uid\r\nSUMMARY:Task $uid\r\n{$extra}END:VTODO\r\nEND:VCALENDAR\r\n";
	}

	private static function card(string $uid, string $extra = ''): string {
		return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\nFN:Person $uid\r\n{$extra}END:VCARD\r\n";
	}

	private static function collection(string $root, string $type): string {
		return '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:' . ($type === 'addressbook' ? 'carddav' : 'caldav') . '"><d:response><d:href>' . $root . '</d:href><d:propstat><d:prop>'
			. '<d:resourcetype><d:collection/><c:' . $type . '/></d:resourcetype><d:current-user-privilege-set><d:privilege><d:all/></d:privilege></d:current-user-privilege-set>'
			. '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response></d:multistatus>';
	}
}
