<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

// The parts of Nextcloud Mail 6.0 this app relies on. The integration tests run
// against the real classes and fail if these signatures no longer match.

namespace OCA\Mail\Db {
	use OCP\AppFramework\Db\Entity;
	use OCP\IUser;

	/**
	 * @method string getUserId()
	 * @method void setUserId(string $userId)
	 * @method string getEmail()
	 * @method void setEmail(string $email)
	 * @method string getAuthMethod()
	 * @method void setAuthMethod(string $method)
	 * @method string|null getOauthAccessToken()
	 * @method void setOauthAccessToken(string $token)
	 * @method string|null getOauthRefreshToken()
	 * @method void setOauthRefreshToken(string $token)
	 * @method bool|null getOauthNeedsReauth()
	 * @method void setOauthNeedsReauth(bool $needsReauth)
	 * @method int|null getOauthTokenTtl()
	 * @method void setOauthTokenTtl(int|null $ttl)
	 */
	class MailAccount extends Entity {
		protected $userId;
		protected $email;
		protected $authMethod;
		protected $oauthAccessToken;
		protected $oauthRefreshToken;
		protected $oauthNeedsReauth;
		protected $oauthTokenTtl;
	}

	/**
	 * @method string getEmailDomain()
	 * @method void setEmailDomain(string $emailDomain)
	 * @method string getClientId()
	 * @method void setClientId(string $clientId)
	 * @method string|null getClientSecret()
	 * @method void setClientSecret(string|null $clientSecret)
	 * @method string getScope()
	 * @method void setScope(string $scope)
	 */
	class OidcProvider extends Entity {
		protected $emailDomain;
		protected $clientId;
		protected $clientSecret;
		protected $scope;
	}

	class MailAccountMapper {
		/**
		 * @throws \OCP\AppFramework\Db\DoesNotExistException
		 * @throws \OCP\AppFramework\Db\MultipleObjectsReturnedException
		 */
		public function findProvisionedAccount(IUser $user): MailAccount {
			throw new \LogicException();
		}
	}
}

namespace OCA\Mail {
	use OCA\Mail\Db\MailAccount;

	class Account {
		public function __construct(
			private MailAccount $account,
		) {
		}

		public function getMailAccount(): MailAccount {
			return $this->account;
		}
	}
}

namespace OCA\Mail\Integration {
	use OCA\Mail\Account;
	use OCA\Mail\Db\OidcProvider;

	class OidcIntegration {
		/** @return OidcProvider[] */
		public function getProviders(): array {
			throw new \LogicException();
		}

		public function getProviderForAccount(Account $account): ?OidcProvider {
			throw new \LogicException();
		}

		/** @return array{authorization_endpoint: string, token_endpoint: string, introspection_endpoint: string|null} */
		public function getEndpoints(OidcProvider $provider): array {
			throw new \LogicException();
		}

		public function refresh(Account $account): Account {
			throw new \LogicException();
		}

		public function getRedirectUrl(): string {
			throw new \LogicException();
		}
	}
}

namespace OCA\Mail\Service {
	use OCA\Mail\Db\MailAccount;

	class AccountService {
		public function update(MailAccount $account): MailAccount {
			throw new \LogicException();
		}
	}
}

namespace OCA\Mail\Service\Provisioning {
	use OCP\IUser;

	class Manager {
		/** @return \OCP\AppFramework\Db\Entity[] */
		public function getConfigs(): array {
			throw new \LogicException();
		}

		public function provisionSingleUser(array $provisionings, IUser $user): bool {
			throw new \LogicException();
		}
	}
}

namespace OCA\Mail\Controller {
	use OCP\AppFramework\Controller;

	class PageController extends Controller {
	}
}
