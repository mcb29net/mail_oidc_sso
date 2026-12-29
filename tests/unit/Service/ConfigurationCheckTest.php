<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Service;

use OCA\Mail\Db\OidcProvider;
use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\MailOidcSso\Exception\StalwartException;
use OCA\MailOidcSso\Service\ConfigurationCheck;
use OCA\MailOidcSso\Service\Settings;
use OCA\MailOidcSso\Service\StalwartClient;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\ProviderMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class ConfigurationCheckTest extends TestCase {
	private const SCOPE = 'openid urn:ietf:params:oauth:scope:mail';

	public static function configurations(): array {
		return [
			'complete' => [[], []],
			'not configured' => [['configured' => false], ['Not configured, run occ mail_oidc_sso:configure']],
			'unknown login provider' => [['login' => 'other'], ['user_oidc has no provider authentik']],
			'no provisioning' => [['configs' => []], ['Mail has no provisioning configuration']],
			'no scope' => [['scope' => 'openid urn:ietf:params:oauth:scope:mailbox'], ['Mail provider example.org: missing scope urn:ietf:params:oauth:scope:mail']],
			'other server' => [['endpoint' => 'https://auth.example.org/token'], ['Mail has no OpenID Connect provider that uses https://mail.example.org']],
			'paused' => [['paused' => true], ['Paused because Stalwart refused the service account, run occ mail_oidc_sso:configure']],
			'Stalwart error' => [['error' => 'Not authorized'], ['Stalwart: Not authorized']],
			'no service account' => [['exists' => false], ['Stalwart has no account sso@example.org']],
			'several problems' => [['configs' => [], 'error' => 'down'], ['Mail has no provisioning configuration', 'Stalwart: down']],
		];
	}

	#[DataProvider('configurations')]
	public function testRun(array $changes, array $expected): void {
		$state = $changes + [
			'configured' => true, 'login' => 'authentik', 'configs' => ['config'], 'scope' => self::SCOPE,
			'endpoint' => 'https://mail.example.org/auth/token', 'paused' => false, 'error' => null, 'exists' => true,
		];
		$settings = $this->createStub(Settings::class);
		$settings->method('isConfigured')->willReturn($state['configured']);
		$settings->method('getLoginProvider')->willReturn('authentik');
		$settings->method('getUrl')->willReturn('https://mail.example.org');
		$settings->method('getServiceAccount')->willReturn('sso@example.org');
		$settings->method('isPaused')->willReturn($state['paused']);

		$loginProvider = new Provider();
		$loginProvider->setIdentifier($state['login']);
		$providerMapper = $this->createStub(ProviderMapper::class);
		$providerMapper->method('getProviders')->willReturn([$loginProvider]);
		$manager = $this->createStub(Manager::class);
		$manager->method('getConfigs')->willReturn($state['configs']);
		$mailProvider = new OidcProvider();
		$mailProvider->setEmailDomain('example.org');
		$mailProvider->setScope($state['scope']);
		$oidc = $this->createStub(OidcIntegration::class);
		$oidc->method('getProviders')->willReturn([$mailProvider]);
		$oidc->method('getEndpoints')->willReturn(['authorization_endpoint' => '', 'token_endpoint' => $state['endpoint'], 'introspection_endpoint' => null]);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([[ProviderMapper::class, $providerMapper], [Manager::class, $manager], [OidcIntegration::class, $oidc]]);
		$stalwart = $this->createStub(StalwartClient::class);
		if ($state['error'] !== null) {
			$stalwart->method('accountExists')->willThrowException(new StalwartException($state['error']));
		} else {
			$stalwart->method('accountExists')->willReturn($state['exists']);
		}

		self::assertSame($expected, (new ConfigurationCheck($container, $settings, $stalwart))->run());
	}
}
