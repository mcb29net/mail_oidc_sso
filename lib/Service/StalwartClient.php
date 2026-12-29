<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

use OCA\MailOidcSso\Exception\ServiceAccountRejectedException;
use OCA\MailOidcSso\Exception\StalwartException;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ISecureRandom;

class StalwartClient {
	private const TIMEOUT = 5;

	public function __construct(
		private IClientService $clientService,
		private ISecureRandom $random,
		private Settings $settings,
	) {
	}

	/**
	 * Whether a user account has this address as primary address or alias.
	 *
	 * Must be called before signIn(): Stalwart counts a sign-in for a missing
	 * account as a failed login and bans the IP address after too many of them.
	 *
	 * @throws StalwartException
	 */
	public function accountExists(string $email): bool {
		[$name, $domain] = self::split($email);
		$domainId = $this->getDomainId($domain);
		// The text filter also searches aliases, but matches more than exact addresses
		$responses = $this->call([
			['x:Account/query', ['filter' => ['name' => $name, 'domainId' => $domainId]], 'name'],
			['x:Account/get', ['#ids' => ['resultOf' => 'name', 'name' => 'x:Account/query', 'path' => '/ids']], 'byName'],
			['x:Account/query', ['filter' => ['text' => $name, 'domainId' => $domainId]], 'text'],
			['x:Account/get', ['#ids' => ['resultOf' => 'text', 'name' => 'x:Account/query', 'path' => '/ids']], 'byText'],
		]);
		foreach (array_merge((array)($responses['byName']['list'] ?? []), (array)($responses['byText']['list'] ?? [])) as $account) {
			if (!is_array($account) || ($account['@type'] ?? '') !== 'User') {
				continue;
			}
			foreach ([$account, ...array_values((array)($account['aliases'] ?? []))] as $address) {
				if (strcasecmp((string)($address['name'] ?? ''), $name) === 0 && ($address['domainId'] ?? '') === $domainId) {
					return true;
				}
			}
		}
		return false;
	}

	/** @throws StalwartException */
	public function createAccount(string $email, string $displayName): void {
		[$name, $domain] = self::split($email);
		$response = $this->call([['x:Account/set', ['create' => ['new' => [
			'@type' => 'User',
			'name' => $name,
			'domainId' => $this->getDomainId($domain),
			'description' => $displayName,
		]]], 'create']])['create'];
		if (!isset($response['created']['new'])) {
			throw new StalwartException("Could not create the account $email: " . ($response['notCreated']['new']['description'] ?? 'unknown error'));
		}
	}

	/**
	 * Run the OAuth authorization code flow on behalf of a user.
	 *
	 * @return array{access_token: string, expires_in: int, refresh_token?: string}
	 * @throws StalwartException
	 */
	public function signIn(string $email, string $tokenEndpoint, string $clientId, ?string $clientSecret, string $redirectUri, string $scope): array {
		$verifier = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
		$login = $this->decode($this->post($this->settings->getUrl() . '/api/auth', ['json' => [
			'type' => 'authCode',
			// "account%service" signs in to account with the credentials of service
			'accountName' => $email . '%' . $this->settings->getServiceAccount(),
			'accountSecret' => $this->settings->getServicePassword(),
			'consent' => true,
			'query' => http_build_query([
				'client_id' => $clientId,
				'redirect_uri' => $redirectUri,
				'response_type' => 'code',
				'scope' => $scope,
				'state' => $this->random->generate(32, ISecureRandom::CHAR_ALPHANUMERIC),
				'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
				'code_challenge_method' => 'S256',
			]),
		]]));

		parse_str((string)parse_url((string)($login['location'] ?? ''), PHP_URL_QUERY), $callback);
		$type = (string)($login['type'] ?? 'unknown');
		if ($type !== 'authenticated' || !is_string($callback['code'] ?? null)) {
			$reason = $callback['error_description'] ?? $login['detail'] ?? $login['reason'] ?? $callback['error'] ?? null;
			throw new StalwartException("Sign-in for $email refused: $type" . (is_string($reason) ? " ($reason)" : ''));
		}

		$body = [
			'grant_type' => 'authorization_code',
			'code' => $callback['code'],
			'redirect_uri' => $redirectUri,
			'client_id' => $clientId,
			'code_verifier' => $verifier,
		];
		if ($clientSecret !== null) {
			$body['client_secret'] = $clientSecret;
		}
		$token = $this->decode($this->post($tokenEndpoint, ['body' => $body]));
		if (!is_string($token['access_token'] ?? null)) {
			throw new StalwartException("No token issued for $email: " . (is_string($token['error'] ?? null) ? $token['error'] : 'unknown error'));
		}
		$result = [
			'access_token' => $token['access_token'],
			'expires_in' => (int)($token['expires_in'] ?? 300),
		];
		if (is_string($token['refresh_token'] ?? null)) {
			$result['refresh_token'] = $token['refresh_token'];
		}
		return $result;
	}

	/** @throws StalwartException */
	private function getDomainId(string $domain): string {
		$id = $this->call([['x:Domain/query', ['filter' => ['name' => $domain]], 'domain']])['domain']['ids'][0] ?? null;
		if (!is_string($id)) {
			throw new StalwartException("Stalwart does not host the domain $domain");
		}
		return $id;
	}

	/**
	 * Call the management API as the service account.
	 *
	 * @param list<array{string, array<string, mixed>, string}> $calls JMAP method calls
	 * @return array<string, array<string, mixed>> responses by call id
	 * @throws StalwartException
	 */
	private function call(array $calls): array {
		$response = $this->post($this->settings->getUrl() . '/jmap/', [
			'auth' => [$this->settings->getServiceAccount(), $this->settings->getServicePassword()],
			'json' => ['using' => ['urn:ietf:params:jmap:core', 'urn:stalwart:jmap'], 'methodCalls' => $calls],
		]);
		if ($response->getStatusCode() === 401) {
			throw new ServiceAccountRejectedException('Stalwart refused the service account');
		}
		$results = [];
		foreach ($this->decode($response)['methodResponses'] ?? [] as [$name, $arguments, $id]) {
			if ($name === 'error') {
				throw new StalwartException("$id: " . ($arguments['description'] ?? $arguments['type'] ?? 'unknown error'));
			}
			$results[$id] = $arguments;
		}
		foreach ($calls as [, , $id]) {
			if (!isset($results[$id])) {
				throw new StalwartException("Unexpected answer from Stalwart (HTTP {$response->getStatusCode()})");
			}
		}
		return $results;
	}

	/** @throws StalwartException */
	private function post(string $url, array $options): IResponse {
		try {
			return $this->clientService->newClient()->post($url, $options + [
				'headers' => ['Accept' => 'application/json'],
				'timeout' => self::TIMEOUT,
				'http_errors' => false,
				// Never forward credentials to another address
				'allow_redirects' => false,
			]);
		} catch (\Exception $e) {
			// The original exception is dropped, its trace may contain the credentials
			throw new StalwartException('Could not reach Stalwart: ' . $e->getMessage());
		}
	}

	/** @throws StalwartException */
	private function decode(IResponse $response): array {
		$data = json_decode((string)$response->getBody(), true);
		if (!is_array($data)) {
			throw new StalwartException("Unexpected answer from Stalwart (HTTP {$response->getStatusCode()})");
		}
		return $data;
	}

	/** @return array{string, string} */
	private static function split(string $email): array {
		$at = (int)strrpos($email, '@');
		return [substr($email, 0, $at), substr($email, $at + 1)];
	}
}
