<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\AppInfo;

use OCA\MailOidcSso\Listener\LoginListener;
use OCA\MailOidcSso\Middleware\MailMiddleware;
use OCA\UserOIDC\Event\UserObtainedTokenEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'mail_oidc_sso';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(UserObtainedTokenEvent::class, LoginListener::class);
		$context->registerMiddleware(MailMiddleware::class, true);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
