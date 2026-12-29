<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Command;

use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\UserOIDC\Db\ProviderMapper;
use OCP\IAppConfig;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command {
	private const SCOPES = ['openid', 'email', 'offline_access', 'urn:ietf:params:oauth:scope:mail'];

	public function __construct(
		private IAppConfig $appConfig,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mail_oidc_sso:check');
		$this->setDescription('Check that user_oidc and Mail are configured for automatic sign-in');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$errors = [];
		if (!class_exists(ProviderMapper::class)) {
			$errors[] = 'user_oidc is not enabled';
		}
		if (!class_exists(OidcIntegration::class)) {
			$errors[] = 'Mail 6.0 or newer is not enabled';
		}
		if ($errors === []) {
			$errors = $this->checkConfiguration();
		}

		foreach ($errors as $error) {
			$output->writeln('<error>' . $error . '</error>');
		}
		if ($errors === []) {
			$output->writeln('<info>Configuration OK</info>');
		}
		return $errors === [] ? self::SUCCESS : self::FAILURE;
	}

	/** @return string[] */
	private function checkConfiguration(): array {
		$errors = [];
		$loginClients = [];
		foreach (Server::get(ProviderMapper::class)->getProviders() as $provider) {
			$loginClients[$provider->getClientId()] = $provider;
		}

		$mailProviders = Server::get(OidcIntegration::class)->getProviders();
		if ($mailProviders === []) {
			$errors[] = 'Mail has no OpenID Connect provider';
		}
		foreach ($mailProviders as $mailProvider) {
			$login = $loginClients[$mailProvider->getClientId()] ?? null;
			if ($login === null) {
				$errors[] = "Mail provider {$mailProvider->getEmailDomain()}: no user_oidc provider has the client ID {$mailProvider->getClientId()}";
				continue;
			}
			$missing = array_diff(self::SCOPES, explode(' ', $login->getScope()));
			if ($missing !== []) {
				$errors[] = "user_oidc provider {$login->getIdentifier()}: missing scopes: " . implode(' ', $missing);
			}
		}

		$configs = Server::get(Manager::class)->getConfigs();
		if ($configs === []) {
			$errors[] = 'Mail has no provisioning configuration';
		}
		foreach ($configs as $config) {
			if ($config->getMasterPasswordEnabled() === true) {
				$errors[] = "Mail provisioning {$config->getProvisioningDomain()}: disable the master password, it is not needed";
			}
		}

		if ($this->appConfig->getValueString('user_oidc', 'store_login_token', '0', lazy: true) === '1') {
			$errors[] = 'user_oidc store_login_token is enabled: user_oidc and Mail would revoke the refresh token of each other';
		}
		return $errors;
	}
}
