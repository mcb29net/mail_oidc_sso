<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Integration;

use OCA\Mail\Account;
use OCA\Mail\Controller\PageController;
use OCA\Mail\Db\MailAccount;
use OCA\Mail\Db\MailAccountMapper;
use OCA\Mail\Db\MailboxMapper;
use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Protocol\ProtocolFactory;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\MailOidcSso\Middleware\MailMiddleware;
use OCA\MailOidcSso\Service\ConfigurationCheck;
use OCA\MailOidcSso\Service\Settings;
use OCA\MailOidcSso\Service\StalwartClient;
use OCA\UserOIDC\Db\ProviderMapper;
use OCA\UserOIDC\Event\UserObtainedTokenEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Http\Client\IClientService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\TestCase;

class MailSignInTest extends TestCase {
	private const URL = 'https://mail.example.test';
	private const SERVICE_ACCOUNT = 'nextcloud-sso@example.test';
	private const SERVICE_PASSWORD = 'Service-Pass-1234';

	/** @var list<IUser> */
	private array $users = [];

	public static function setUpBeforeClass(): void {
		$oidc = Server::get(OidcIntegration::class);
		if ($oidc->getProviders() === []) {
			$oidc->createProvider([
				'name' => 'Stalwart', 'emailDomain' => 'example.test',
				'imapHost' => 'mail.example.test', 'imapPort' => 993, 'imapSslMode' => 'ssl',
				'smtpHost' => 'mail.example.test', 'smtpPort' => 465, 'smtpSslMode' => 'ssl',
				'manualEndpoints' => false, 'discoveryUrl' => self::URL . '/.well-known/openid-configuration',
				'clientId' => 'nextcloud', 'clientSecret' => 'client-secret-1234',
				'scope' => 'openid offline_access urn:ietf:params:oauth:scope:mail',
			]);
		}
	}

	protected function setUp(): void {
		$this->configure();
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		foreach ($this->users as $user) {
			Server::get(Manager::class)->unprovisionSingleUser($user->getUID());
			$user->delete();
		}
	}

	private function configure(string $password = self::SERVICE_PASSWORD, bool $createAccounts = true): void {
		Server::get(Settings::class)->save(self::URL, self::SERVICE_ACCOUNT, $password, 'authentik', $createAccounts);
	}

	private function createUser(string $email): IUser {
		$user = Server::get(IUserManager::class)->createUser('u' . bin2hex(random_bytes(6)), bin2hex(random_bytes(16)));
		self::assertInstanceOf(IUser::class, $user);
		$user->setSystemEMailAddress($email);
		$this->users[] = $user;
		return $user;
	}

	/** What user_oidc does at the end of a login */
	private function logIn(IUser $user, string $email): void {
		$idToken = 'h.' . rtrim(strtr(base64_encode(json_encode(['email' => $email], JSON_THROW_ON_ERROR)), '+/', '-_'), '=') . '.s';
		$provider = Server::get(ProviderMapper::class)->findProviderByIdentifier('authentik');
		Server::get(IEventDispatcher::class)->dispatchTyped(new UserObtainedTokenEvent($user->getUID(), null, ['id_token' => $idToken], $provider, []));
	}

	/** What Nextcloud does for each Mail request */
	private function openMail(IUser $user): void {
		$session = Server::get(IUserSession::class);
		$session->setUser($user);
		$controller = (new \ReflectionClass(PageController::class))->newInstanceWithoutConstructor();
		Server::get(MailMiddleware::class)->beforeController($controller, 'index');
	}

	private function account(IUser $user): MailAccount {
		return Server::get(MailAccountMapper::class)->findProvisionedAccount($user);
	}

	private function accessToken(IUser $user): string {
		return Server::get(ICrypto::class)->decrypt((string)$this->account($user)->getOauthAccessToken());
	}

	/** @return string|null whose mailbox the stored token opens */
	private function mailboxOwner(IUser $user): ?string {
		$response = Server::get(IClientService::class)->newClient()->get(self::URL . '/auth/userinfo', [
			'headers' => ['Authorization' => 'Bearer ' . $this->accessToken($user)],
			'http_errors' => false,
		]);
		return json_decode((string)$response->getBody(), true)['email'] ?? null;
	}

	/** Make Mail renew the token on next use */
	private function expire(IUser $user, ?string $refreshToken = null): void {
		$account = $this->account($user);
		$account->setOauthTokenTtl(1);
		if ($refreshToken !== null) {
			$account->setOauthRefreshToken(Server::get(ICrypto::class)->encrypt($refreshToken));
		}
		Server::get(MailAccountMapper::class)->update($account);
	}

	/** Forget the last attempt, as if five minutes had passed */
	private function allowRetry(IUser $user): void {
		Server::get(\OCP\Config\IUserConfig::class)->deleteUserConfig($user->getUID(), 'mail_oidc_sso', 'retry_at');
	}

	public function testConfigurationCheck(): void {
		self::assertSame([], Server::get(ConfigurationCheck::class)->run());
	}

	public function testExistingAccountOpensOverImap(): void {
		$user = $this->createUser('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');

		$account = $this->account($user);
		self::assertSame('xoauth2', $account->getAuthMethod());
		self::assertNull($account->getInboundPassword());
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));

		Server::get(ProtocolFactory::class)->mailboxConnector(new Account($account))->syncAll(new Account($account), true);
		$names = array_map(static fn ($mailbox) => $mailbox->getName(), Server::get(MailboxMapper::class)->findAll(new Account($account)));
		self::assertContains('INBOX', $names);
	}

	public function testAlias(): void {
		$user = $this->createUser('nickname@example.test');
		$this->logIn($user, 'nickname@example.test');
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}

	public function testMissingAccountIsCreatedOnce(): void {
		$email = 'new' . bin2hex(random_bytes(4)) . '@example.test';
		self::assertFalse(Server::get(StalwartClient::class)->accountExists($email));
		$user = $this->createUser($email);
		$this->logIn($user, $email);
		self::assertSame($email, $this->mailboxOwner($user));

		$token = $this->accessToken($user);
		$this->logIn($user, $email);
		$this->openMail($user);
		self::assertSame($token, $this->accessToken($user), 'Valid tokens must be kept');
	}

	public function testAccountIsNotCreatedUnlessEnabled(): void {
		$this->configure(createAccounts: false);
		$email = 'new' . bin2hex(random_bytes(4)) . '@example.test';
		$user = $this->createUser($email);
		$this->logIn($user, $email);
		self::assertFalse(Server::get(StalwartClient::class)->accountExists($email));
		self::assertNotSame('xoauth2', $this->account($user)->getAuthMethod());
	}

	/** Users can edit the address in their profile, which Mail provisions as is */
	public function testEditedAddressDoesNotOpenAnotherMailbox(): void {
		$user = $this->createUser('existing.user@example.test');
		$user->setSystemEMailAddress('victim@example.test');
		$this->logIn($user, 'existing.user@example.test');
		$this->openMail($user);
		self::assertNotSame('xoauth2', $this->account($user)->getAuthMethod());

		$user->setSystemEMailAddress('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
		$user->setSystemEMailAddress('victim@example.test');
		$this->expire($user);
		$this->allowRetry($user);
		$this->openMail($user);
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}

	public function testUserWithoutOidcLoginIsIgnored(): void {
		$user = $this->createUser('victim@example.test');
		$this->openMail($user);
		self::assertSame('', Server::get(Settings::class)->getSignedInEmail($user->getUID()));
	}

	public function testMailRenewsTokens(): void {
		$user = $this->createUser('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');
		$old = $this->accessToken($user);
		$this->expire($user);

		$account = Server::get(OidcIntegration::class)->refresh(new Account($this->account($user)))->getMailAccount();
		Server::get(MailAccountMapper::class)->update($account);

		self::assertNotSame($old, $this->accessToken($user));
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}

	public function testOpeningMailReplacesRevokedTokens(): void {
		$user = $this->createUser('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');
		$this->expire($user, 'revoked');
		$this->allowRetry($user);
		$this->openMail($user);
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}

	/** Mail 6.0.0 deletes all provisioned accounts when it is disabled and enabled again */
	public function testOpeningMailRestoresDeletedAccount(): void {
		$user = $this->createUser('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');
		Server::get(Manager::class)->unprovisionSingleUser($user->getUID());
		$this->allowRetry($user);
		$this->openMail($user);
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}

	public function testRejectedServiceAccountPausesTheApp(): void {
		$this->configure(password: 'wrong');
		$user = $this->createUser('existing.user@example.test');
		$this->logIn($user, 'existing.user@example.test');
		self::assertTrue(Server::get(Settings::class)->isPaused());
		self::assertNotSame([], Server::get(ConfigurationCheck::class)->run());

		$this->configure();
		$this->logIn($user, 'existing.user@example.test');
		self::assertSame('existing.user@example.test', $this->mailboxOwner($user));
	}
}
