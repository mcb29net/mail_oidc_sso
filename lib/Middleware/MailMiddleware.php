<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Middleware;

use OCA\MailOidcSso\Service\MailSignIn;
use OCP\AppFramework\Middleware;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Signs the user in again when they open Mail and their account lost its tokens,
 * for example after a password change in Stalwart. Runs for the requests of every
 * app, so it must do nothing for the others.
 */
class MailMiddleware extends Middleware {
	public function __construct(
		private ContainerInterface $container,
		private IUserSession $userSession,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function beforeController($controller, $methodName): void {
		if (!str_starts_with($controller::class, 'OCA\\Mail\\Controller\\')) {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}
		try {
			$this->container->get(MailSignIn::class)->ensure($user);
		} catch (\Throwable $e) {
			$this->logger->error('Automatic Mail sign-in failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}
