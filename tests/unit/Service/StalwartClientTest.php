<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Tests\Service;

use OCA\MailOidcSso\Exception\ServiceAccountRejectedException;
use OCA\MailOidcSso\Exception\StalwartException;
use OCA\MailOidcSso\Service\Settings;
use OCA\MailOidcSso\Service\StalwartClient;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StalwartClientTest extends TestCase {
	private const TOKEN_ENDPOINT = 'https://mail.example.org/auth/token';

	/** @var list<array{url: string, options: array}> */
	private array $requests = [];
	/** @var list<IResponse|\Exception> */
	private array $responses = [];
	private StalwartClient $client;

	protected function setUp(): void {
		$http = $this->createStub(IClient::class);
		$http->method('post')->willReturnCallback(function (string $url, array $options): IResponse {
			$this->requests[] = ['url' => $url, 'options' => $options];
			$response = array_shift($this->responses) ?? self::fail("Unexpected request to $url");
			if ($response instanceof \Exception) {
				throw $response;
			}
			return $response;
		});
		$clientService = $this->createStub(IClientService::class);
		$clientService->method('newClient')->willReturn($http);
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(static fn (int $length): string => str_repeat('r', $length));
		$settings = $this->createStub(Settings::class);
		$settings->method('getUrl')->willReturn('https://mail.example.org');
		$settings->method('getServiceAccount')->willReturn('sso@example.org');
		$settings->method('getServicePassword')->willReturn('s3cret');
		$this->client = new StalwartClient($clientService, $random, $settings);
	}

	private function willRespond(array|string $body, int $status = 200): void {
		$response = $this->createStub(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn(is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
		$this->responses[] = $response;
	}

	private function willFindDomain(string ...$ids): void {
		$this->willRespond(['methodResponses' => [['x:Domain/query', ['ids' => $ids], 'domain']]]);
	}

	private function willFindAccounts(array $byName, array $byText = []): void {
		$this->willRespond(['methodResponses' => [
			['x:Account/query', ['ids' => []], 'name'],
			['x:Account/get', ['list' => $byName], 'byName'],
			['x:Account/query', ['ids' => []], 'text'],
			['x:Account/get', ['list' => $byText], 'byText'],
		]]);
	}

	private function signIn(?string $clientSecret = 'client-secret'): array {
		return $this->client->signIn('alice@example.org', self::TOKEN_ENDPOINT, 'nextcloud', $clientSecret, 'https://cloud.example.org/callback', 'openid mail');
	}

	public static function accounts(): array {
		$alice = ['@type' => 'User', 'name' => 'alice', 'domainId' => 'd1', 'aliases' => []];
		return [
			'primary address' => [[$alice], [], true],
			'different case' => [[['name' => 'Alice'] + $alice], [], true],
			'alias' => [[], [['name' => 'other', 'aliases' => ['0' => ['name' => 'alice', 'domainId' => 'd1']]] + $alice], true],
			'alias in another domain' => [[], [['name' => 'other', 'aliases' => ['0' => ['name' => 'alice', 'domainId' => 'd2']]] + $alice], false],
			'partial match' => [[], [['name' => 'alice.smith'] + $alice], false],
			'group' => [[['@type' => 'Group'] + $alice], [], false],
			'none' => [[], [], false],
		];
	}

	#[DataProvider('accounts')]
	public function testAccountExists(array $byName, array $byText, bool $expected): void {
		$this->willFindDomain('d1');
		$this->willFindAccounts($byName, $byText);

		self::assertSame($expected, $this->client->accountExists('alice@example.org'));
		self::assertSame('https://mail.example.org/jmap/', $this->requests[1]['url']);
		self::assertSame(['sso@example.org', 's3cret'], $this->requests[1]['options']['auth']);
	}

	public function testUnknownDomain(): void {
		$this->willFindDomain();
		$this->expectExceptionMessage('Stalwart does not host the domain example.org');
		$this->client->accountExists('alice@example.org');
	}

	public function testRejectedServiceAccount(): void {
		$this->willRespond(['title' => 'Unauthorized'], 401);
		$this->expectException(ServiceAccountRejectedException::class);
		$this->client->accountExists('alice@example.org');
	}

	public function testMissingPermission(): void {
		$this->willRespond(['methodResponses' => [['error', ['type' => 'forbidden', 'description' => 'Not authorized'], 'domain']]]);
		$this->expectExceptionMessage('domain: Not authorized');
		$this->client->accountExists('alice@example.org');
	}

	public static function invalidAnswers(): array {
		return ['HTML' => ['<html></html>', 502], 'other JSON' => [['title' => 'Rate limited'], 429], 'missing result' => [['methodResponses' => []], 200]];
	}

	#[DataProvider('invalidAnswers')]
	public function testInvalidAnswer(array|string $body, int $status): void {
		$this->willRespond($body, $status);
		$this->expectException(StalwartException::class);
		$this->expectExceptionMessage("Unexpected answer from Stalwart (HTTP $status)");
		$this->client->accountExists('alice@example.org');
	}

	public function testCreateAccount(): void {
		$this->willFindDomain('d1');
		$this->willRespond(['methodResponses' => [['x:Account/set', ['created' => ['new' => ['id' => 'a']]], 'create']]]);

		$this->client->createAccount('alice@example.org', 'Alice');

		self::assertSame(
			['create' => ['new' => ['@type' => 'User', 'name' => 'alice', 'domainId' => 'd1', 'description' => 'Alice']]],
			$this->requests[1]['options']['json']['methodCalls'][0][1],
		);
	}

	public function testCreateAccountRefused(): void {
		$this->willFindDomain('d1');
		$this->willRespond(['methodResponses' => [['x:Account/set', ['notCreated' => ['new' => ['description' => 'Quota reached']]], 'create']]]);
		$this->expectExceptionMessage('Could not create the account alice@example.org: Quota reached');
		$this->client->createAccount('alice@example.org', 'Alice');
	}

	public function testSignIn(): void {
		$this->willRespond(['type' => 'authenticated', 'location' => 'https://cloud.example.org/callback?code=c0de&state=x']);
		$this->willRespond(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 3600, 'token_type' => 'bearer']);

		self::assertSame(['access_token' => 'at', 'expires_in' => 3600, 'refresh_token' => 'rt'], $this->signIn());

		[$login, $token] = $this->requests;
		self::assertSame('https://mail.example.org/api/auth', $login['url']);
		self::assertSame('alice@example.org%sso@example.org', $login['options']['json']['accountName']);
		parse_str($login['options']['json']['query'], $query);
		self::assertSame('openid mail', $query['scope']);
		self::assertSame('https://cloud.example.org/callback', $query['redirect_uri']);

		self::assertSame(self::TOKEN_ENDPOINT, $token['url']);
		self::assertSame('c0de', $token['options']['body']['code']);
		self::assertSame('client-secret', $token['options']['body']['client_secret']);
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $token['options']['body']['code_verifier'], true)), '+/', '-_'), '=');
		self::assertSame($challenge, $query['code_challenge']);
		foreach ($this->requests as $request) {
			self::assertFalse($request['options']['allow_redirects']);
		}
	}

	public function testPublicClientSendsNoSecret(): void {
		$this->willRespond(['type' => 'authenticated', 'location' => 'https://cloud.example.org/callback?code=c0de']);
		$this->willRespond(['access_token' => 'at']);
		self::assertSame(['access_token' => 'at', 'expires_in' => 300], $this->signIn(null));
		self::assertArrayNotHasKey('client_secret', $this->requests[1]['options']['body']);
	}

	public static function refusedLogins(): array {
		return [
			'failure' => [['type' => 'failure'], 'refused: failure'],
			'wrong redirect URI' => [['type' => 'invalid', 'error' => 'invalid_request', 'reason' => 'redirectUriMismatch'], 'refused: invalid (redirectUriMismatch)'],
			'wrong scope' => [['type' => 'redirect', 'location' => 'https://cloud.example.org/callback?error=invalid_scope&error_description=Not+allowed'], 'refused: redirect (Not allowed)'],
			'no code' => [['type' => 'authenticated', 'location' => 'https://cloud.example.org/callback'], 'refused: authenticated'],
			'error page' => [['title' => 'Not Found'], 'refused: unknown'],
		];
	}

	#[DataProvider('refusedLogins')]
	public function testRefusedLogin(array $answer, string $message): void {
		$this->willRespond($answer);
		$this->expectExceptionMessage("Sign-in for alice@example.org $message");
		$this->signIn();
	}

	public function testRefusedToken(): void {
		$this->willRespond(['type' => 'authenticated', 'location' => 'https://cloud.example.org/callback?code=c0de']);
		$this->willRespond(['error' => 'invalid_client'], 400);
		$this->expectExceptionMessage('No token issued for alice@example.org: invalid_client');
		$this->signIn();
	}

	public function testUnreachableServerDoesNotLeakCredentials(): void {
		$this->responses[] = new \Exception('Connection refused', 0, new \Exception('s3cret'));
		try {
			$this->signIn();
			self::fail('Expected an exception');
		} catch (StalwartException $e) {
			self::assertSame('Could not reach Stalwart: Connection refused', $e->getMessage());
			self::assertNull($e->getPrevious());
		}
	}
}
