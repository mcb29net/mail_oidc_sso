<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Service;

use OCA\MailOidcSso\Service\VerifiedEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VerifiedEmailTest extends TestCase {
	private static function token(array $claims): string {
		return 'header.' . rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=') . '.signature';
	}

	public static function tokens(): array {
		return [
			'address' => [self::token(['email' => 'alice@example.org']), 'alice@example.org'],
			'mixed case' => [self::token(['email' => 'Alice@Example.org']), 'alice@example.org'],
			'base64url characters' => [self::token(['email' => 'alice@example.org', 'name' => 'ÿÿÿ???>>>']), 'alice@example.org'],
			'no email' => [self::token(['sub' => 'alice']), null],
			'not a string' => [self::token(['email' => ['alice@example.org']]), null],
			'not an address' => [self::token(['email' => 'alice']), null],
			// Would open the mailbox of bob
			'impersonation' => [self::token(['email' => 'bob@example.org%alice@example.org']), null],
			'percent in local part' => [self::token(['email' => 'bob%alice@example.org']), null],
			'line break' => [self::token(['email' => "alice@example.org\n"]), null],
			'encrypted token' => ['a.b.c.d.e', null],
			'empty' => ['', null],
			'garbage' => ['a.b.c', null],
		];
	}

	#[DataProvider('tokens')]
	public function testFromIdToken(string $token, ?string $expected): void {
		self::assertSame($expected, VerifiedEmail::fromIdToken($token, 'email'));
	}

	public function testCustomClaim(): void {
		$token = self::token(['email' => 'private@example.com', 'work' => 'alice@example.org']);
		self::assertSame('alice@example.org', VerifiedEmail::fromIdToken($token, 'work'));
	}
}
