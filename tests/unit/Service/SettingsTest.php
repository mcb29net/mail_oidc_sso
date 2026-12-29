<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Service;

use OCA\MailOidcSso\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase {
	private const NOW = 1000000;

	private IAppConfig&MockObject $appConfig;
	private IUserConfig&MockObject $userConfig;
	private Settings $settings;

	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userConfig = $this->createMock(IUserConfig::class);
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$this->settings = new Settings($this->appConfig, $this->userConfig, $time);
	}

	public function testPasswordIsStoredEncrypted(): void {
		$sensitive = [];
		$this->appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value, bool $lazy = false, bool $isSensitive = false) use (&$sensitive): bool {
				$sensitive[$key] = $isSensitive;
				return true;
			}
		);
		$this->appConfig->expects(self::once())->method('deleteKey')->with('mail_oidc_sso', 'paused_until');

		$this->settings->save('https://mail.example.org', 'sso@example.org', 'secret', 'authentik', true);

		self::assertSame(['url' => false, 'service_account' => false, 'service_password' => true, 'login_provider' => false], $sensitive);
	}

	public static function missingValues(): array {
		return [[null, true], ['url', false], ['service_account', false], ['service_password', false], ['login_provider', false]];
	}

	#[DataProvider('missingValues')]
	public function testIsConfigured(?string $missing, bool $expected): void {
		$this->appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key): string => $key === $missing ? '' : 'value');
		self::assertSame($expected, $this->settings->isConfigured());
	}

	public function testPauseLastsOneHour(): void {
		$this->appConfig->expects(self::once())->method('setValueInt')->with('mail_oidc_sso', 'paused_until', self::NOW + 3600);
		$this->settings->pause();
	}

	public function testIsPaused(): void {
		$this->appConfig->method('getValueInt')->willReturn(self::NOW + 1, self::NOW);
		self::assertTrue($this->settings->isPaused());
		self::assertFalse($this->settings->isPaused());
	}

	public function testRetryDelay(): void {
		$this->userConfig->expects(self::once())->method('setValueInt')->with('alice', 'mail_oidc_sso', 'retry_at', self::NOW + 300);
		$this->settings->delayRetry('alice');

		$this->userConfig->method('getValueInt')->willReturn(self::NOW + 1, self::NOW);
		self::assertFalse($this->settings->canRetry('alice'));
		self::assertTrue($this->settings->canRetry('alice'));
	}
}
