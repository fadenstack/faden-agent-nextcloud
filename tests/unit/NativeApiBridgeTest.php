<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\NativeApiBridge;
use OCA\FadenstackAgent\Providers\NativeRequest;
use OCA\FadenstackAgent\Service\Problem;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeApiBridgeTest extends TestCase {
	private function fixture(array $settings = [], string $address = 'https://cloud.test/nextcloud'): array {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default = '') => $settings[$key] ?? $default);
		$config->method('getSystemValueString')->willReturn($address);
		$clients = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$clients->method('newClient')->willReturn($client);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $settings[$name] ?? match ($name) {
			'Cookie' => 'native_session=fixture-only', 'requesttoken' => 'native-csrf', default => 'must-not-be-forwarded',
		});
		$session = $this->createMock(ISession::class);
		$session->method('getId')->willReturn('native-session-id');
		$users = $this->createMock(IUserSession::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users->method('getUser')->willReturn($user);
		return [new NativeApiBridge($config, $clients, $request, $session, $users), $client, $session];
	}

	public function testDelegatesOnlyToCanonicalInstanceAfterClosingSession(): void {
		[$bridge, $client, $session] = $this->fixture();
		$closed = false;
		$session->expects(self::once())->method('close')->willReturnCallback(static function () use (&$closed): void {
			$closed = true;
		});
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(207);
		$response->method('getBody')->willReturn('<d:multistatus/>');
		$response->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Content-Type' ? 'application/xml' : '');
		$client->expects(self::once())->method('request')->with('PROPFIND', 'https://cloud.test/nextcloud/remote.php/dav/calendars/alice/',
			self::callback(static function (array $options) use (&$closed): bool {
				self::assertTrue($closed, 'The sibling request must not wait on our session lock');
				self::assertFalse($options['allow_redirects']);
				self::assertFalse($options['cookies']);
				self::assertSame('native_session=fixture-only', $options['headers']['Cookie']);
				self::assertSame('native-csrf', $options['headers']['requesttoken']);
				self::assertArrayNotHasKey('Authorization', $options['headers']);
				self::assertArrayNotHasKey('X-Fadenstack-Agent-Token', $options['headers']);
				return true;
			}))->willReturn($response);
		self::assertSame(207, $bridge->send(NativeRequest::calendarCollections('alice'))['status']);
	}

	public static function routes(): array {
		$routes = [];
		foreach (['at the root' => 'https://cloud.test', 'in a subfolder' => 'https://cloud.test/nextcloud'] as $where => $address) {
			$routes["an app route, $where"] = [$address, NativeRequest::mail('alice', 'accounts'), $address . '/index.php/apps/mail/api/accounts'];
			$routes["an app route with parameters, $where"] = [$address, NativeRequest::mail('alice', 'messages', 7), $address . '/index.php/apps/mail/api/messages?mailboxId=7&limit=20&view=singleton'];
			$routes["a change on an app route, $where"] = [$address, NativeRequest::mail('alice', 'create_draft'), $address . '/index.php/apps/mail/api/drafts'];
			$routes["another app's route, $where"] = [$address, NativeRequest::content('alice', 'notes', 'settings'), $address . '/index.php/apps/notes/api/v1/settings'];
			$routes["an OCS route, $where"] = [$address, NativeRequest::talkRooms('alice'), $address . '/ocs/v2.php/apps/spreed/api/v4/room?format=json&noStatusUpdate=1&includeStatus=false&includeLastMessage=false'];
			$routes["a WebDAV route, $where"] = [$address, NativeRequest::calendarCollections('alice'), $address . '/remote.php/dav/calendars/alice/'];
		}
		return $routes;
	}

	/**
	 * An app's own route goes through index.php, so it also works on a Nextcloud without short addresses
	 * (htaccess.RewriteBase). OCS and WebDAV routes have their own entry points and stay as they are.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('routes')]
	public function testAnAppRouteGoesThroughIndexPhp(string $address, NativeRequest $request, string $url): void {
		[$bridge, $client] = $this->fixture([], $address);
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn('{}');
		$response->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Content-Type' ? 'application/json' : '');
		$client->expects(self::once())->method('request')->with($request->method, $url, self::anything())->willReturn($response);
		$bridge->send($request);
	}

	public function testForeignActorIsRefusedBeforeAnyNativeRequest(): void {
		[$bridge, $client] = $this->fixture();
		$client->expects(self::never())->method('request');
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::calendarCollections('bob'));
	}

	public function testDifferentConfiguredOriginCannotReceiveNativeCookies(): void {
		[$bridge, $client] = $this->fixture(['native_api_base' => 'https://faden.test']);
		$client->expects(self::never())->method('request');
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::calendarCollections('alice'));
	}

	public function testCookieHeaderInjectionIsRefused(): void {
		[$bridge, $client] = $this->fixture(['Cookie' => "session=x\r\nAuthorization: x"]);
		$client->expects(self::never())->method('request');
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::calendarCollections('alice'));
	}

	public function testNativeRedirectIsNotReportedAsSuccess(): void {
		[$bridge, $client] = $this->fixture();
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(302);
		$client->method('request')->willReturn($response);
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::calendarCollections('alice'));
	}

	public function testOnlyTalkHistoryAcceptsTheNativeEmpty304Response(): void {
		[$bridge, $client] = $this->fixture();
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(304);
		$response->method('getBody')->willReturn('');
		$client->method('request')->willReturn($response);
		self::assertSame(304, $bridge->send(NativeRequest::talk('alice', 'history', 'abcd1234'))['status']);
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::mail('alice', 'message', 1));
	}

	public function testTalkEmptyResponseCannotHideUnexpectedContent(): void {
		[$bridge, $client] = $this->fixture();
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(304);
		$response->method('getBody')->willReturn('unverified content');
		$client->method('request')->willReturn($response);
		$this->expectException(Problem::class);
		$bridge->send(NativeRequest::talk('alice', 'history', 'abcd1234'));
	}

	public function testBoundedStreamIsClosedOnOversizeFailure(): void {
		[$bridge, $client] = $this->fixture();
		$body = fopen('php://temp', 'r+');
		fwrite($body, str_repeat('x', NativeApiBridge::MAX_BYTES + 1));
		rewind($body);
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(207);
		$response->method('getBody')->willReturn($body);
		$client->method('request')->willReturn($response);
		try {
			$bridge->send(NativeRequest::calendarCollections('alice'));
			self::fail('Oversized response accepted');
		} catch (Problem $error) {
			self::assertSame(413, $error->status);
			self::assertFalse(is_resource($body));
		}
	}

	public static function sizes(): array {
		$list = static fn () => NativeRequest::content('alice', 'notes', 'list');
		return [
			'a list above the limit for other answers' => [$list, NativeApiBridge::MAX_BYTES + 1, true],
			'a list of 4 MB' => [$list, NativeRequest::LIST_BYTES, true],
			'a list above 4 MB' => [$list, NativeRequest::LIST_BYTES + 1, false],
			'the pages of a collective' => [static fn () => NativeRequest::content('alice', 'collectives', 'pages', 3), NativeApiBridge::MAX_BYTES + 1, true],
			'the lists and cards of a board' => [static fn () => NativeRequest::structured('alice', 'deck', 'stacks', 3), NativeApiBridge::MAX_BYTES + 1, true],
			'the rows of a table' => [static fn () => NativeRequest::structured('alice', 'tables', 'rows', 3), NativeApiBridge::MAX_BYTES + 1, true],
			'one note' => [static fn () => NativeRequest::content('alice', 'notes', 'note', 0, 5), NativeApiBridge::MAX_BYTES + 1, false],
			'one card' => [static fn () => NativeRequest::structured('alice', 'deck', 'card', 3, 4, 2), NativeApiBridge::MAX_BYTES + 1, false],
			'the answers of a form' => [static fn () => NativeRequest::content('alice', 'forms', 'submissions', 3), NativeApiBridge::MAX_BYTES + 1, false],
		];
	}

	/**
	 * The server takes up to 4 MB from an app's list, so a long list is answered in part instead of refused
	 * (NativeList). Other answers keep the 512 KB limit. With and without a Content-Length header.
	 */
	#[DataProvider('sizes')]
	public function testAListMayBeLargerThanOtherAnswers(callable $route, int $bytes, bool $accepted): void {
		foreach ([true, false] as $announced) {
			[$bridge, $client] = $this->fixture();
			$body = fopen('php://temp', 'r+');
			fwrite($body, str_repeat('x', $bytes));
			rewind($body);
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(200);
			$response->method('getBody')->willReturn($body);
			$response->method('getHeader')->willReturnCallback(static fn ($key) => $key === 'Content-Length' && $announced ? (string)$bytes : '');
			$client->method('request')->willReturn($response);
			try {
				self::assertSame($bytes, strlen($bridge->send($route())['body']));
				self::assertTrue($accepted, 'An answer above its limit was accepted.');
			} catch (Problem $error) {
				self::assertFalse($accepted, 'A list within 4 MB was refused.');
				self::assertSame(413, $error->status);
			}
		}
	}

	public function testClosedRouteRejectsEncodedAndRawTraversalBeforeDispatch(): void {
		foreach (['..', '../bob', 'x/y', "x\r\nDepth: 4", 'https://other.test'] as $id) {
			try {
				NativeRequest::calendarObject('alice', $id, 'event.ics');
				self::fail('Unsafe identifier accepted');
			} catch (Problem) {
				self::assertTrue(true);
			}
		}
		self::assertStringContainsString('/%252e%252e/', NativeRequest::calendarObject('alice', '%2e%2e', 'event.ics')->path);
	}
}
