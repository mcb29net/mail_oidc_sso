<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

use OCA\Mail\Account;
use OCA\Mail\Db\MailAccountMapper;
use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\AccountService;
use OCA\Mail\Service\Provisioning\Manager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Server;
use Psr\Log\LoggerInterface;

class TokenSeeder {
	public function __construct(
		private IUserManager $userManager,
		private ICrypto $crypto,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Store the login token in the provisioned Mail account of the user, creating the
	 * account if needed. Mail renews the token on its own from then on.
	 *
	 * @param array<string, mixed> $token token endpoint response
	 * @param string $clientId OAuth client the token was issued to
	 */
	public function seed(string $userId, array $token, string $clientId): bool {
		if (!class_exists(OidcIntegration::class)) {
			$this->logger->warning('Mail 6.0 or newer is required, OIDC token ignored');
			return false;
		}
		$user = $this->userManager->get($userId);
		if ($user === null || empty($token['access_token'])) {
			return false;
		}

		// Mail is resolved here, not in the constructor, so that the app loads without it
		$manager = Server::get(Manager::class);
		if (!$manager->provisionSingleUser($manager->getConfigs(), $user)) {
			$this->logger->debug('No Mail provisioning for user {user}', ['user' => $userId]);
			return false;
		}
		try {
			$mailAccount = Server::get(MailAccountMapper::class)->findProvisionedAccount($user);
		} catch (DoesNotExistException) {
			return false;
		}

		// Mail refreshes with the client of the provider it finds for the email domain. A
		// refresh token only works with the client it was issued to, and a token must not
		// be sent to a mail server that belongs to another provider.
		$provider = Server::get(OidcIntegration::class)->getProviderForAccount(new Account($mailAccount));
		if ($provider === null || $provider->getClientId() !== $clientId) {
			$this->logger->warning('No Mail OIDC provider with client ID {client} for the email domain of user {user}', [
				'client' => $clientId,
				'user' => $userId,
			]);
			return false;
		}

		$refreshToken = $token['refresh_token'] ?? null;
		if ($refreshToken === null) {
			$this->logger->warning('No refresh token received for user {user}, is the offline_access scope requested?', ['user' => $userId]);
		}

		$mailAccount->setAuthMethod('xoauth2');
		$mailAccount->setOauthAccessToken($this->crypto->encrypt($token['access_token']));
		$mailAccount->setOauthRefreshToken($refreshToken === null ? null : $this->crypto->encrypt($refreshToken));
		$mailAccount->setOauthTokenTtl($this->timeFactory->getTime() + (int)($token['expires_in'] ?? 300));
		$mailAccount->setOauthNeedsReauth(false);
		Server::get(AccountService::class)->update($mailAccount);
		return true;
	}
}
