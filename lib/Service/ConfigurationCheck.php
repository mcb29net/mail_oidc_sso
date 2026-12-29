<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\MailOidcSso\Exception\StalwartException;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\ProviderMapper;
use Psr\Container\ContainerInterface;

class ConfigurationCheck {
	private const MAIL_SCOPE = 'urn:ietf:params:oauth:scope:mail';

	public function __construct(
		private ContainerInterface $container,
		private Settings $settings,
		private StalwartClient $stalwart,
	) {
	}

	/** @return list<string> problems found, empty if everything is fine */
	public function run(): array {
		if (!class_exists(ProviderMapper::class)) {
			return ['user_oidc is not enabled'];
		}
		if (!class_exists(OidcIntegration::class)) {
			return ['Mail 6.0 or newer is not enabled'];
		}
		if (!$this->settings->isConfigured()) {
			return ['Not configured, run occ mail_oidc_sso:configure'];
		}
		return [...$this->checkNextcloud(), ...$this->checkStalwart()];
	}

	/** @return list<string> */
	private function checkNextcloud(): array {
		$problems = [];
		$identifiers = array_map(static fn (Provider $provider): string => $provider->getIdentifier(), $this->container->get(ProviderMapper::class)->getProviders());
		if (!in_array($this->settings->getLoginProvider(), $identifiers, true)) {
			$problems[] = "user_oidc has no provider {$this->settings->getLoginProvider()}";
		}
		if ($this->container->get(Manager::class)->getConfigs() === []) {
			$problems[] = 'Mail has no provisioning configuration';
		}

		$oidc = $this->container->get(OidcIntegration::class);
		$found = false;
		foreach ($oidc->getProviders() as $provider) {
			try {
				$tokenEndpoint = $oidc->getEndpoints($provider)['token_endpoint'];
			} catch (\Exception $e) {
				$problems[] = "Mail provider {$provider->getEmailDomain()}: {$e->getMessage()}";
				continue;
			}
			if (!str_starts_with($tokenEndpoint, $this->settings->getUrl() . '/')) {
				continue;
			}
			$found = true;
			if (!in_array(self::MAIL_SCOPE, explode(' ', $provider->getScope()), true)) {
				$problems[] = "Mail provider {$provider->getEmailDomain()}: missing scope " . self::MAIL_SCOPE;
			}
		}
		if (!$found) {
			$problems[] = "Mail has no OpenID Connect provider that uses {$this->settings->getUrl()}";
		}
		return $problems;
	}

	/** @return list<string> */
	private function checkStalwart(): array {
		if ($this->settings->isPaused()) {
			return ['Paused because Stalwart refused the service account, run occ mail_oidc_sso:configure'];
		}
		try {
			$exists = $this->stalwart->accountExists($this->settings->getServiceAccount());
			return $exists ? [] : ["Stalwart has no account {$this->settings->getServiceAccount()}"];
		} catch (StalwartException $e) {
			return ['Stalwart: ' . $e->getMessage()];
		}
	}
}
