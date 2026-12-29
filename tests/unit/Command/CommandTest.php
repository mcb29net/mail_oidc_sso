<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Command;

use OCA\MailOidcSso\Command\Check;
use OCA\MailOidcSso\Command\Configure;
use OCA\MailOidcSso\Service\ConfigurationCheck;
use OCA\MailOidcSso\Service\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CommandTest extends TestCase {
	private const VALID = ['--url' => 'https://mail.example.org/', '--service-account' => 'sso@example.org', '--login-provider' => 'authentik'];

	protected function tearDown(): void {
		putenv(Configure::PASSWORD_ENV);
	}

	private static function tester(Command $command): CommandTester {
		$application = new Application();
		$application->add($command);
		return new CommandTester($command);
	}

	public function testConfigureWithEnvironment(): void {
		putenv(Configure::PASSWORD_ENV . '=s3cret');
		$settings = $this->createMock(Settings::class);
		$settings->expects(self::once())->method('save')->with('https://mail.example.org', 'sso@example.org', 's3cret', 'authentik', true);
		$tester = self::tester(new Configure($settings));
		self::assertSame(Command::SUCCESS, $tester->execute(self::VALID + ['--create-accounts' => true], ['interactive' => false]));
		self::assertStringNotContainsString('s3cret', $tester->getDisplay());
	}

	public function testConfigureAsksForPassword(): void {
		$settings = $this->createMock(Settings::class);
		$settings->expects(self::once())->method('save')->with('https://mail.example.org', 'sso@example.org', 'typed', 'authentik', false);
		$tester = self::tester(new Configure($settings));
		$tester->setInputs(['typed']);
		self::assertSame(Command::SUCCESS, $tester->execute(self::VALID));
	}

	public static function invalidOptions(): array {
		return [
			'plain HTTP' => [['--url' => 'http://mail.example.org'], '--url'],
			'no URL' => [['--url' => ''], '--url'],
			'not an address' => [['--service-account' => 'sso'], '--service-account'],
			'impersonation' => [['--service-account' => 'bob%sso@example.org'], '--service-account'],
			'no provider' => [['--login-provider' => ''], '--login-provider'],
			'no password' => [[], 'password'],
		];
	}

	#[DataProvider('invalidOptions')]
	public function testConfigureRejectsInvalidOptions(array $options, string $message): void {
		$settings = $this->createMock(Settings::class);
		$settings->expects(self::never())->method('save');
		$tester = self::tester(new Configure($settings));
		self::assertSame(Command::INVALID, $tester->execute($options + self::VALID, ['interactive' => false]));
		self::assertStringContainsString($message, $tester->getDisplay());
	}

	public function testCheck(): void {
		$check = $this->createStub(ConfigurationCheck::class);
		$check->method('run')->willReturn([], ['First problem', 'Second problem']);
		$tester = self::tester(new Check($check));
		self::assertSame(Command::SUCCESS, $tester->execute([]));
		self::assertStringContainsString('Configuration OK', $tester->getDisplay());
		self::assertSame(Command::FAILURE, $tester->execute([]));
		self::assertStringContainsString("First problem\nSecond problem", $tester->getDisplay(true));
	}
}
