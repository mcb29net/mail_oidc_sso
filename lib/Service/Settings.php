<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

use OCA\MailOidcSso\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;

class Settings {
	private const PAUSE_SECONDS = 3600;
	private const RETRY_SECONDS = 300;

	public function __construct(
		private IAppConfig $appConfig,
		private IUserConfig $userConfig,
		private ITimeFactory $timeFactory,
	) {
	}

	public function save(string $url, string $serviceAccount, string $password, string $loginProvider, bool $createAccounts): void {
		$this->appConfig->setValueString(Application::APP_ID, 'url', $url, lazy: true);
		$this->appConfig->setValueString(Application::APP_ID, 'service_account', $serviceAccount, lazy: true);
		$this->appConfig->setValueString(Application::APP_ID, 'service_password', $password, lazy: true, sensitive: true);
		$this->appConfig->setValueString(Application::APP_ID, 'login_provider', $loginProvider, lazy: true);
		$this->appConfig->setValueBool(Application::APP_ID, 'create_accounts', $createAccounts, lazy: true);
		$this->appConfig->deleteKey(Application::APP_ID, 'paused_until');
	}

	public function isConfigured(): bool {
		return $this->getUrl() !== '' && $this->getServiceAccount() !== '' && $this->getServicePassword() !== '' && $this->getLoginProvider() !== '';
	}

	/** @return string Stalwart base URL without trailing slash */
	public function getUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'url', lazy: true);
	}

	public function getServiceAccount(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'service_account', lazy: true);
	}

	public function getServicePassword(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'service_password', lazy: true);
	}

	/** @return string identifier of the only user_oidc provider whose email claims are trusted */
	public function getLoginProvider(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'login_provider', lazy: true);
	}

	public function shouldCreateAccounts(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'create_accounts', lazy: true);
	}

	/** Stop calling Stalwart for everybody after it refused the service account */
	public function pause(): void {
		$this->appConfig->setValueInt(Application::APP_ID, 'paused_until', $this->timeFactory->getTime() + self::PAUSE_SECONDS, lazy: true);
	}

	public function isPaused(): bool {
		return $this->appConfig->getValueInt(Application::APP_ID, 'paused_until', lazy: true) > $this->timeFactory->getTime();
	}

	/** @return string address the identity provider vouched for at the last login, '' if none */
	public function getVerifiedEmail(string $userId): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, 'verified_email', lazy: true);
	}

	public function setVerifiedEmail(string $userId, string $email): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, 'verified_email', $email, lazy: true);
	}

	/** @return string address the tokens stored in Mail were issued for */
	public function getSignedInEmail(string $userId): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, 'signed_in_email', lazy: true);
	}

	public function setSignedInEmail(string $userId, string $email): void {
		$this->userConfig->setValueString($userId, Application::APP_ID, 'signed_in_email', $email, lazy: true);
	}

	public function canRetry(string $userId): bool {
		return $this->userConfig->getValueInt($userId, Application::APP_ID, 'retry_at', lazy: true) <= $this->timeFactory->getTime();
	}

	public function delayRetry(string $userId): void {
		$this->userConfig->setValueInt($userId, Application::APP_ID, 'retry_at', $this->timeFactory->getTime() + self::RETRY_SECONDS, lazy: true);
	}
}
