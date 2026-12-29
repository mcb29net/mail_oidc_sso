<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\AppInfo;

use OCA\MailOidcSso\Listener\TokenListener;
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
		// Only a class name: harmless when user_oidc is not installed
		$context->registerEventListener(UserObtainedTokenEvent::class, TokenListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
