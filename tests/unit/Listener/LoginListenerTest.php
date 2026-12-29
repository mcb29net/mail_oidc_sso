<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Listener;

use OCA\MailOidcSso\Listener\LoginListener;
use OCA\MailOidcSso\Service\MailSignIn;
use OCA\MailOidcSso\Service\Settings;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Event\UserObtainedTokenEvent;
use OCA\UserOIDC\Service\ProviderService;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LoginListenerTest extends TestCase {
	private Settings&MockObject $settings;
	private MailSignIn&MockObject $mailSignIn;
	private LoggerInterface&MockObject $logger;
	private LoginListener $listener;

	protected function setUp(): void {
		$this->settings = $this->createMock(Settings::class);
		$this->settings->method('isConfigured')->willReturn(true);
		$this->settings->method('getLoginProvider')->willReturn('authentik');
		$this->mailSignIn = $this->createMock(MailSignIn::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$providerService = $this->createStub(ProviderService::class);
		$providerService->method('getSetting')->willReturn('email');
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userManager = $this->createStub(IUserManager::class);
		$userManager->method('get')->willReturnMap([['alice', $user], ['ghost', null]]);
		$this->listener = new LoginListener($this->settings, $this->mailSignIn, $providerService, $userManager, $this->logger);
	}

	private static function event(array $claims, string $userId = 'alice', string $identifier = 'authentik', ?array $oldToken = null): UserObtainedTokenEvent {
		$provider = new Provider();
		$provider->setId(1);
		$provider->setIdentifier($identifier);
		$idToken = 'h.' . rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=') . '.s';
		return new UserObtainedTokenEvent($userId, $oldToken, ['id_token' => $idToken], $provider, []);
	}

	public function testSignsInWithVerifiedAddress(): void {
		$this->settings->expects(self::once())->method('setVerifiedEmail')->with('alice', 'alice@example.org');
		$this->mailSignIn->expects(self::once())->method('ensure')->with(self::isInstanceOf(IUser::class), true);
		$this->listener->handle(self::event(['email' => 'alice@example.org']));
	}

	public function testForgetsAddressThatIsNoLongerVouchedFor(): void {
		$this->settings->expects(self::once())->method('setVerifiedEmail')->with('alice', '');
		$this->logger->expects(self::once())->method('warning');
		$this->listener->handle(self::event([]));
	}

	public function testIgnoresOtherEvents(): void {
		$this->settings->expects(self::never())->method('setVerifiedEmail');
		$this->mailSignIn->expects(self::never())->method('ensure');
		$claims = ['email' => 'alice@example.org'];
		$this->listener->handle(new Event());
		$this->listener->handle(self::event($claims, oldToken: ['id_token' => 'x']));
		$this->listener->handle(self::event($claims, userId: 'ghost'));
		// Another provider could let its users choose any address
		$this->listener->handle(self::event($claims, identifier: 'other'));
	}

	public function testNeverBreaksLogin(): void {
		$this->mailSignIn->method('ensure')->willThrowException(new \Error('Mail changed'));
		$this->logger->expects(self::once())->method('error');
		$this->listener->handle(self::event(['email' => 'alice@example.org']));
	}
}
