<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Middleware;

use OCA\Mail\Controller\PageController;
use OCA\MailOidcSso\Middleware\MailMiddleware;
use OCA\MailOidcSso\Service\MailSignIn;
use OCP\AppFramework\Controller;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class MailMiddlewareTest extends TestCase {
	private MailSignIn&MockObject $mailSignIn;
	private LoggerInterface&MockObject $logger;
	private ContainerInterface&MockObject $container;

	protected function setUp(): void {
		$this->mailSignIn = $this->createMock(MailSignIn::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturn($this->mailSignIn);
	}

	private function middleware(bool $loggedIn = true): MailMiddleware {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($loggedIn ? $this->createStub(IUser::class) : null);
		return new MailMiddleware($this->container, $session, $this->logger);
	}

	private function mailController(): Controller {
		return new PageController('mail', $this->createStub(IRequest::class));
	}

	public function testSignsInOnMailRequests(): void {
		$this->mailSignIn->expects(self::once())->method('ensure');
		$this->middleware()->beforeController($this->mailController(), 'index');
	}

	public function testDoesNothingForOtherApps(): void {
		$this->container->expects(self::never())->method('get');
		$this->middleware()->beforeController(new class('files', $this->createStub(IRequest::class)) extends Controller {
		}, 'index');
	}

	public function testDoesNothingWithoutUser(): void {
		$this->mailSignIn->expects(self::never())->method('ensure');
		$this->middleware(loggedIn: false)->beforeController($this->mailController(), 'index');
	}

	public function testNeverBreaksMail(): void {
		$this->mailSignIn->method('ensure')->willThrowException(new \Error('Mail changed'));
		$this->logger->expects(self::once())->method('error');
		$this->middleware()->beforeController($this->mailController(), 'index');
	}
}
