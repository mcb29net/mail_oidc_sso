<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Service;

/**
 * Reads the address of a user from the ID token of their login.
 *
 * The address in the Nextcloud profile must never be used instead: users can edit
 * it, and the service account can open the mailbox of any address.
 */
class VerifiedEmail {
	/**
	 * @param string $idToken token whose signature user_oidc has already verified
	 * @return string|null lower-case address, null if there is no usable one
	 */
	public static function fromIdToken(string $idToken, string $claim): ?string {
		$parts = explode('.', $idToken);
		if (count($parts) !== 3) {
			return null;
		}
		$claims = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/'), true), true);
		$email = is_array($claims) ? ($claims[$claim] ?? null) : null;
		// "%" separates the account from the service account in Stalwart logins
		if (!is_string($email) || str_contains($email, '%') || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			return null;
		}
		return strtolower($email);
	}
}
