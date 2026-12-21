<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCA\FadenstackAgent\Providers\ProviderPolicy;
use OCA\FadenstackAgent\Service\Configuration;
use OCA\FadenstackAgent\Service\Problem;
use OCA\FadenstackAgent\Service\ScopePolicy;
use OCA\FadenstackAgent\SharedAi\Settings;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;

/**
 * Protected data (special categories of personal data) needs a Fadenstack server set up for it, as the settings page says.
 * An organisation's scope policy may call its downstream "configured"; with shared AI that does not carry over, so the
 * panel's checks and the providers refuse protected sources (ASVS 5.0 V8.2.1).
 */
final class SharedAiProtectedDataTest extends TestCase {
	/** An organisation's own scope policy that allows protected sources and says its downstream is set up for them. */
	private const PROTECTED_POLICY = [
		'revision' => 'protected-test', 'sources' => [['kind' => 'user-files']], 'destinations' => [], 'tools' => ScopePolicy::FILE_TOOLS,
		'sourceClasses' => ['standard', 'protected'], 'downstreamPolicy' => 'configured', 'destinationAudiences' => ['private'],
		'movements' => [['source' => 'protected', 'destination' => 'private']], 'classificationDefault' => 'standard',
	];

	private function policy(bool $shared): array {
		$values = ['integration_enabled' => '1', 'server_url' => 'https://cloud.example.test', ScopePolicy::CONFIG_KEY => json_encode(self::PROTECTED_POLICY, JSON_THROW_ON_ERROR)];
		if ($shared) {
			$values += [Configuration::MODE_KEY => Configuration::MODE_SHARED, Settings::URL_KEY => 'https://ai.example.com/v1'];
		}
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(static fn ($app, $key, $default) => $values[$key] ?? $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserSession::class);
		$users->method('getUser')->willReturn($user);
		return (new ScopePolicy($config, $this->createMock(IRootFolder::class), $users, $this->createMock(IManager::class)))
			->getPolicy('alice', $shared ? 'https://ai.example.com' : 'https://cloud.example.test');
	}

	public function testWithAServerTheOrganisationsConfiguredDownstreamStays(): void {
		$policy = $this->policy(false);
		self::assertSame(Configuration::MODE_SERVER, $policy['aiMode']);
		self::assertSame('configured', $policy['downstreamPolicy']);
	}

	public function testWithSharedAiTheDownstreamIsUnverifiedWhateverThePolicySays(): void {
		$policy = $this->policy(true);
		self::assertSame(Configuration::MODE_SHARED, $policy['aiMode']);
		self::assertSame('unverified', $policy['downstreamPolicy']);
	}

	public function testAProviderRefusesAProtectedSourceWithSharedAiAndAcceptsItWithAServer(): void {
		$providers = (new \ReflectionClass(ProviderPolicy::class))->newInstanceWithoutConstructor();
		$providers->assertDisclosure(['sourceClass' => 'protected', 'processing' => $this->policy(false)]);
		$providers->assertDisclosure(['sourceClass' => 'standard', 'processing' => $this->policy(true)]);
		$this->expectException(Problem::class);
		$providers->assertDisclosure(['sourceClass' => 'protected', 'processing' => $this->policy(true)]);
	}
}
