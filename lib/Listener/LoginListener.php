<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Listener;

use OCA\MailOidcSso\Service\MailSignIn;
use OCA\MailOidcSso\Service\Settings;
use OCA\MailOidcSso\Service\VerifiedEmail;
use OCA\UserOIDC\Event\UserObtainedTokenEvent;
use OCA\UserOIDC\Service\ProviderService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * @template-implements IEventListener<UserObtainedTokenEvent>
 */
class LoginListener implements IEventListener {
	public function __construct(
		private Settings $settings,
		private MailSignIn $mailSignIn,
		private ProviderService $providerService,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		// The old token is only set when user_oidc renews a token
		if (!$event instanceof UserObtainedTokenEvent || $event->getOldToken() !== null) {
			return;
		}
		try {
			$this->handleLogin($event);
		} catch (\Throwable $e) {
			// Mail problems must never prevent a login
			$this->logger->error('Automatic Mail sign-in failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}

	private function handleLogin(UserObtainedTokenEvent $event): void {
		$provider = $event->getProvider();
		$user = $this->userManager->get($event->getUserId());
		if ($user === null || !$this->settings->isConfigured() || $provider->getIdentifier() !== $this->settings->getLoginProvider()) {
			return;
		}
		$claim = $this->providerService->getSetting($provider->getId(), ProviderService::SETTING_MAPPING_EMAIL, 'email');
		$email = VerifiedEmail::fromIdToken((string)($event->getNewToken()['id_token'] ?? ''), $claim);
		if ($email === null) {
			$this->logger->warning('The ID token of user {user} has no valid address in the claim {claim}, automatic Mail sign-in skipped', [
				'user' => $user->getUID(),
				'claim' => $claim,
			]);
		}
		$this->settings->setVerifiedEmail($user->getUID(), $email ?? '');
		$this->mailSignIn->ensure($user, isLogin: true);
	}
}
