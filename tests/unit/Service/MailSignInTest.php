<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Service;

use OCA\Mail\Account;
use OCA\Mail\Db\MailAccount;
use OCA\Mail\Db\MailAccountMapper;
use OCA\Mail\Db\OidcProvider;
use OCA\Mail\Integration\OidcIntegration;
use OCA\Mail\Service\AccountService;
use OCA\Mail\Service\Provisioning\Manager;
use OCA\MailOidcSso\Exception\ServiceAccountRejectedException;
use OCA\MailOidcSso\Exception\StalwartException;
use OCA\MailOidcSso\Service\MailSignIn;
use OCA\MailOidcSso\Service\Settings;
use OCA\MailOidcSso\Service\StalwartClient;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class MailSignInTest extends TestCase {
	private const NOW = 1000000;
	private const EMAIL = 'alice@example.org';
	private const TOKEN = ['access_token' => 'at', 'expires_in' => 3600, 'refresh_token' => 'rt'];

	private Settings&MockObject $settings;
	private StalwartClient&MockObject $stalwart;
	private LoggerInterface&MockObject $logger;
	private Manager&MockObject $manager;
	private OidcIntegration&MockObject $oidc;
	private AccountService&MockObject $accountService;
	private IUser $user;
	private OidcProvider $provider;
	private ?MailAccount $account;
	private MailSignIn $signIn;

	private bool $configured = true;
	private bool $paused = false;
	private bool $canRetry = true;
	private bool $createAccounts = false;
	private bool $provisioned = true;
	private string $verifiedEmail = self::EMAIL;
	private string $signedInEmail = '';
	private string $tokenEndpoint = 'https://mail.example.org/auth/token';

	protected function setUp(): void {
		$this->account = new MailAccount();
		$this->account->setUserId('alice');
		$this->account->setEmail(self::EMAIL);
		$this->account->setAuthMethod('password');
		$this->provider = new OidcProvider();
		$this->provider->setClientId('nextcloud');
		$this->provider->setClientSecret('encrypted(client-secret)');
		$this->provider->setScope('openid mail');

		$this->user = $this->createStub(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->user->method('getDisplayName')->willReturn('Alice');

		$this->settings = $this->createMock(Settings::class);
		$this->settings->method('isConfigured')->willReturnCallback(fn (): bool => $this->configured);
		$this->settings->method('isPaused')->willReturnCallback(fn (): bool => $this->paused);
		$this->settings->method('canRetry')->willReturnCallback(fn (): bool => $this->canRetry);
		$this->settings->method('shouldCreateAccounts')->willReturnCallback(fn (): bool => $this->createAccounts);
		$this->settings->method('getVerifiedEmail')->willReturnCallback(fn (): string => $this->verifiedEmail);
		$this->settings->method('getSignedInEmail')->willReturnCallback(fn (): string => $this->signedInEmail);
		$this->settings->method('getUrl')->willReturn('https://mail.example.org');

		$mapper = $this->createStub(MailAccountMapper::class);
		$mapper->method('findProvisionedAccount')->willReturnCallback(fn (): MailAccount => $this->account ?? throw new DoesNotExistException(''));
		$this->manager = $this->createMock(Manager::class);
		$this->manager->method('getConfigs')->willReturn([]);
		$this->manager->method('provisionSingleUser')->willReturnCallback(fn (): bool => $this->provisioned);
		$this->oidc = $this->createMock(OidcIntegration::class);
		$this->oidc->method('getProviderForAccount')->willReturnCallback(fn (): OidcProvider => $this->provider);
		$this->oidc->method('getEndpoints')->willReturnCallback(fn (): array => ['authorization_endpoint' => '', 'token_endpoint' => $this->tokenEndpoint, 'introspection_endpoint' => null]);
		$this->oidc->method('getRedirectUrl')->willReturn('https://cloud.example.org/callback');
		$this->accountService = $this->createMock(AccountService::class);

		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[MailAccountMapper::class, $mapper],
			[Manager::class, $this->manager],
			[OidcIntegration::class, $this->oidc],
			[AccountService::class, $this->accountService],
		]);
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $value): string => "encrypted($value)");
		$crypto->method('decrypt')->willReturnCallback(static fn (string $value): string => substr($value, strlen('encrypted('), -1));
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$this->stalwart = $this->createMock(StalwartClient::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->signIn = new MailSignIn($container, $this->settings, $this->stalwart, $crypto, $time, $this->logger);
	}

	private function haveTokens(int $ttl): void {
		$this->signedInEmail = self::EMAIL;
		$this->account->setAuthMethod('xoauth2');
		$this->account->setOauthAccessToken('encrypted(old-at)');
		$this->account->setOauthRefreshToken('encrypted(old-rt)');
		$this->account->setOauthTokenTtl($ttl);
	}

	private function expectNoCallToStalwart(): void {
		$this->stalwart->expects(self::never())->method(self::anything());
		$this->accountService->expects(self::never())->method('update');
	}

	public function testSignsIn(): void {
		$this->stalwart->method('accountExists')->with(self::EMAIL)->willReturn(true);
		$this->stalwart->expects(self::never())->method('createAccount');
		$this->stalwart->expects(self::once())->method('signIn')
			->with(self::EMAIL, 'https://mail.example.org/auth/token', 'nextcloud', 'client-secret', 'https://cloud.example.org/callback', 'openid mail')
			->willReturn(self::TOKEN);
		$this->accountService->expects(self::once())->method('update')->with($this->account);
		$this->settings->expects(self::once())->method('setSignedInEmail')->with('alice', self::EMAIL);

		self::assertTrue($this->signIn->ensure($this->user));

		self::assertSame('xoauth2', $this->account->getAuthMethod());
		self::assertSame('encrypted(at)', $this->account->getOauthAccessToken());
		self::assertSame('encrypted(rt)', $this->account->getOauthRefreshToken());
		self::assertSame(self::NOW + 3600, $this->account->getOauthTokenTtl());
		self::assertFalse($this->account->getOauthNeedsReauth());
	}

	public function testKeepsValidTokens(): void {
		$this->haveTokens(self::NOW + 600);
		$this->expectNoCallToStalwart();
		$this->manager->expects(self::never())->method('provisionSingleUser');
		self::assertTrue($this->signIn->ensure($this->user, isLogin: true));
	}

	public static function unusableTokens(): array {
		return [
			'signed in as somebody else' => [function (self $test): void {
				$test->signedInEmail = 'old@example.org';
			}],
			'needs reauthentication' => [function (self $test): void {
				$test->account->setOauthNeedsReauth(true);
			}],
			'reset to password' => [function (self $test): void {
				$test->account->setAuthMethod('password');
			}],
		];
	}

	#[DataProvider('unusableTokens')]
	public function testReplacesUnusableTokens(\Closure $change): void {
		$this->haveTokens(self::NOW + 600);
		$change($this);
		$this->stalwart->method('accountExists')->willReturn(true);
		$this->stalwart->expects(self::once())->method('signIn')->willReturn(self::TOKEN);
		$this->oidc->expects(self::never())->method('refresh');
		self::assertTrue($this->signIn->ensure($this->user));
		self::assertSame('encrypted(rt)', $this->account->getOauthRefreshToken());
	}

	public function testRenewsExpiredTokens(): void {
		$this->haveTokens(self::NOW + 30);
		$this->oidc->expects(self::once())->method('refresh')->willReturnCallback(static function (Account $account): Account {
			$account->getMailAccount()->setOauthTokenTtl(self::NOW + 3600);
			return $account;
		});
		$this->stalwart->expects(self::never())->method(self::anything());
		$this->accountService->expects(self::once())->method('update');
		self::assertTrue($this->signIn->ensure($this->user));
	}

	public function testReplacesRevokedTokens(): void {
		$this->haveTokens(self::NOW - 10);
		$this->oidc->expects(self::once())->method('refresh')->willReturnArgument(0);
		$this->stalwart->method('accountExists')->willReturn(true);
		$this->stalwart->expects(self::once())->method('signIn')->willReturn(self::TOKEN);
		self::assertTrue($this->signIn->ensure($this->user));
	}

	public static function nothingToDo(): array {
		return [
			'not configured' => ['configured', false],
			'no OpenID Connect login' => ['verifiedEmail', ''],
			'paused' => ['paused', true],
			'failed recently' => ['canRetry', false],
			'not provisioned' => ['provisioned', false],
		];
	}

	#[DataProvider('nothingToDo')]
	public function testDoesNothing(string $property, bool|string $value): void {
		$this->$property = $value;
		$this->expectNoCallToStalwart();
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testLoginIgnoresRetryDelayButNotPause(): void {
		$this->canRetry = false;
		$this->stalwart->method('accountExists')->willReturn(true);
		$this->stalwart->expects(self::once())->method('signIn')->willReturn(self::TOKEN);
		self::assertTrue($this->signIn->ensure($this->user, isLogin: true));

		$this->signedInEmail = '';
		$this->paused = true;
		self::assertFalse($this->signIn->ensure($this->user, isLogin: true));
	}

	/** A user can edit the address in their profile, which Mail then provisions */
	public function testNeverOpensMailboxOfEditedAddress(): void {
		$this->account->setEmail('bob@example.org');
		$this->expectNoCallToStalwart();
		$this->logger->expects(self::once())->method('warning');
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testDoesNotSendSecretsToAnotherServer(): void {
		$this->tokenEndpoint = 'https://mail.example.org.evil.example/auth/token';
		$this->expectNoCallToStalwart();
		$this->logger->expects(self::once())->method('error');
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testCreatesMissingAccount(): void {
		$this->createAccounts = true;
		$this->stalwart->method('accountExists')->willReturn(false);
		$this->stalwart->expects(self::once())->method('createAccount')->with(self::EMAIL, 'Alice');
		$this->stalwart->expects(self::once())->method('signIn')->willReturn(self::TOKEN);
		self::assertTrue($this->signIn->ensure($this->user));
	}

	public function testMissingAccountIsNeverTried(): void {
		$this->stalwart->method('accountExists')->willReturn(false);
		$this->stalwart->expects(self::never())->method('createAccount');
		$this->stalwart->expects(self::never())->method('signIn');
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testPausesWhenServiceAccountIsRejected(): void {
		$this->stalwart->method('accountExists')->willThrowException(new ServiceAccountRejectedException(''));
		$this->settings->expects(self::once())->method('pause');
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testFailureDelaysRetryAndKeepsAccount(): void {
		$this->stalwart->method('accountExists')->willThrowException(new StalwartException('down'));
		$this->settings->expects(self::once())->method('delayRetry')->with('alice');
		$this->settings->expects(self::never())->method('pause');
		$this->accountService->expects(self::never())->method('update');
		self::assertFalse($this->signIn->ensure($this->user));
	}

	public function testRefusesTokenThatCannotBeRenewed(): void {
		$this->stalwart->method('accountExists')->willReturn(true);
		$this->stalwart->method('signIn')->willReturn(['access_token' => 'at', 'expires_in' => 3600]);
		$this->accountService->expects(self::never())->method('update');
		self::assertFalse($this->signIn->ensure($this->user));
	}
}
