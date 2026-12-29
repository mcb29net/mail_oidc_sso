<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Listener;

use OCA\MailOidcSso\Service\TokenSeeder;
use OCA\UserOIDC\Event\UserObtainedTokenEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * user_oidc emits the event once the ID token is validated and the user logged in.
 *
 * @template-implements IEventListener<Event>
 */
class TokenListener implements IEventListener {
	public function __construct(
		private TokenSeeder $seeder,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof UserObtainedTokenEvent)) {
			return;
		}
		try {
			$this->seeder->seed($event->getUserId(), $event->getNewToken(), $event->getProvider()->getClientId());
		} catch (\Throwable $e) {
			// A mail problem must never prevent the login
			$this->logger->error('Could not hand the OIDC token to Mail: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
