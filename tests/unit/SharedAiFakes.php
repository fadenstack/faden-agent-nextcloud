<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Tests\Unit;

use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

/** In-memory app settings for shared AI's tests: one store behind both IAppConfig and IConfig, as in Nextcloud. */
final class SharedAiFakes {
	/** @var array<string, string> */
	public array $values = [];
	/** @var array<string, true> */
	public array $sensitive = [];

	public function appConfig(TestCase $test): IAppConfig {
		$config = (new \ReflectionClass($test))->getMethod('createMock')->invoke($test, IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = '', bool $lazy = false): string => $this->values[$key] ?? $default);
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
			$this->values[$key] = $value;
			if ($sensitive) {
				$this->sensitive[$key] = true;
			}
			return true;
		});
		$config->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->values[$key], $this->sensitive[$key]);
		});
		return $config;
	}

	public function config(TestCase $test, array $system = []): IConfig {
		$config = (new \ReflectionClass($test))->getMethod('createMock')->invoke($test, IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->values[$key] ?? $default);
		$config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => is_string($system[$key] ?? null) ? $system[$key] : $default);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = ''): mixed => $system[$key] ?? $default);
		return $config;
	}

	/** A reversible stand-in for Nextcloud's ICrypto that, like it, never stores the plain text. */
	public static function crypto(TestCase $test): ICrypto {
		$crypto = (new \ReflectionClass($test))->getMethod('createMock')->invoke($test, ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $plain, string $password = ''): string => 'sealed:' . base64_encode(strrev($plain)));
		$crypto->method('decrypt')->willReturnCallback(static function (string $sealed, string $password = ''): string {
			if (!str_starts_with($sealed, 'sealed:')) {
				throw new \Exception('HMAC does not match.');
			}
			return strrev((string)base64_decode(substr($sealed, 7), true));
		});
		return $crypto;
	}
}
