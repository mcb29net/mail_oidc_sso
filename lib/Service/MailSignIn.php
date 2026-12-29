<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

use OCA\Mail\Account;
use OCA\Mail\Db\MailAccount;
use OCA\Mail\Db\MailAccountMapper;
use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\AccountService;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\MailOidcSso\Exception\ServiceAccountRejectedException;
use OCA\MailOidcSso\Exception\StalwartException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\Security\ICrypto;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Signs the provisioned Mail account of a user in to Stalwart. Mail renews the
 * tokens on its own from then on.
 */
class MailSignIn {
	public function __construct(
		// Mail is resolved on use, so that this app loads without it
		private ContainerInterface $container,
		private Settings $settings,
		private StalwartClient $stalwart,
		private ICrypto $crypto,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param bool $isLogin whether the user is logging in, which skips the delay after a failure
	 * @return bool whether the account is signed in
	 */
	public function ensure(IUser $user, bool $isLogin = false): bool {
		if (!$this->settings->isConfigured() || !class_exists(OidcIntegration::class)) {
			return false;
		}
		$userId = $user->getUID();
		$email = $this->settings->getVerifiedEmail($userId);
		if ($email === '') {
			return false;
		}
		$account = $this->findAccount($user);
		$hasTokens = $account !== null && $this->hasTokens($account, $email);
		if ($hasTokens && !$this->isExpired($account)) {
			return true;
		}
		if ($this->settings->isPaused() || (!$isLogin && !$this->settings->canRetry($userId))) {
			return false;
		}
		$this->settings->delayRetry($userId);

		try {
			return ($hasTokens && $this->refresh($account)) || $this->signIn($user, $email);
		} catch (ServiceAccountRejectedException $e) {
			$this->settings->pause();
			$this->logger->error('Stalwart refused the service account, automatic sign-in is paused for one hour. Run occ mail_oidc_sso:configure to fix it.', ['exception' => $e]);
		} catch (StalwartException $e) {
			$this->logger->error('Could not sign user {user} in to Stalwart: ' . $e->getMessage(), ['user' => $userId, 'exception' => $e]);
		}
		return false;
	}

	/** @throws StalwartException */
	private function signIn(IUser $user, string $email): bool {
		$userId = $user->getUID();
		$manager = $this->container->get(Manager::class);
		$account = $manager->provisionSingleUser($manager->getConfigs(), $user) ? $this->findAccount($user) : null;
		if ($account === null) {
			$this->logger->debug('No Mail provisioning for user {user}', ['user' => $userId]);
			return false;
		}
		if (strcasecmp($account->getEmail(), $email) !== 0) {
			$this->logger->warning('The Mail account of user {user} does not use the address of their OIDC login, automatic sign-in skipped', ['user' => $userId]);
			return false;
		}

		$oidc = $this->container->get(OidcIntegration::class);
		$provider = $oidc->getProviderForAccount(new Account($account));
		if ($provider === null) {
			throw new StalwartException('Mail has no OpenID Connect provider for this email domain');
		}
		$tokenEndpoint = $oidc->getEndpoints($provider)['token_endpoint'];
		if (!str_starts_with($tokenEndpoint, $this->settings->getUrl() . '/')) {
			throw new StalwartException('The Mail provider for this email domain is not the configured Stalwart server');
		}

		if (!$this->stalwart->accountExists($email)) {
			if (!$this->settings->shouldCreateAccounts()) {
				throw new StalwartException("There is no account $email");
			}
			$this->stalwart->createAccount($email, $user->getDisplayName());
		}
		$clientSecret = $provider->getClientSecret();
		$token = $this->stalwart->signIn(
			$email,
			$tokenEndpoint,
			$provider->getClientId(),
			$clientSecret === null || $clientSecret === '' ? null : $this->crypto->decrypt($clientSecret),
			$oidc->getRedirectUrl(),
			$provider->getScope(),
		);
		if (!isset($token['refresh_token'])) {
			throw new StalwartException('No refresh token issued, allow the refresh token grant for the OAuth client');
		}

		$account->setAuthMethod('xoauth2');
		$account->setOauthAccessToken($this->crypto->encrypt($token['access_token']));
		$account->setOauthRefreshToken($this->crypto->encrypt($token['refresh_token']));
		$account->setOauthTokenTtl($this->timeFactory->getTime() + $token['expires_in']);
		$account->setOauthNeedsReauth(false);
		$this->container->get(AccountService::class)->update($account);
		$this->settings->setSignedInEmail($userId, $email);
		return true;
	}

	/**
	 * Mail cannot tell a revoked token from an unreachable server, because Stalwart does
	 * not announce token introspection. It keeps such a token without reporting it.
	 */
	private function refresh(MailAccount $account): bool {
		$this->container->get(OidcIntegration::class)->refresh(new Account($account));
		if ($this->isExpired($account)) {
			return false;
		}
		$this->container->get(AccountService::class)->update($account);
		return true;
	}

	private function hasTokens(MailAccount $account, string $email): bool {
		return $account->getAuthMethod() === 'xoauth2'
			&& $account->getOauthRefreshToken() !== null
			&& $account->getOauthNeedsReauth() !== true
			&& $this->settings->getSignedInEmail($account->getUserId()) === $email;
	}

	private function isExpired(MailAccount $account): bool {
		// Mail renews tokens during their last minute
		return $this->timeFactory->getTime() > (int)$account->getOauthTokenTtl() - 60;
	}

	private function findAccount(IUser $user): ?MailAccount {
		try {
			return $this->container->get(MailAccountMapper::class)->findProvisionedAccount($user);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			// Mail cleans duplicates up when it provisions the user
			return null;
		}
	}
}
