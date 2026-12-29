<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

// The parts of user_oidc this app relies on.

namespace OCA\UserOIDC\Db {
	use OCP\AppFramework\Db\Entity;

	/**
	 * @method string getIdentifier()
	 * @method void setIdentifier(string $identifier)
	 */
	class Provider extends Entity {
		protected $identifier;
	}

	class ProviderMapper {
		/** @return Provider[] */
		public function getProviders(): array {
			throw new \LogicException();
		}
	}
}

namespace OCA\UserOIDC\Service {
	class ProviderService {
		public const SETTING_MAPPING_EMAIL = 'mappingEmail';

		public function getSetting(int $providerId, string $key, string $default = ''): string {
			throw new \LogicException();
		}
	}
}

namespace OCA\UserOIDC\Event {
	use OCA\UserOIDC\Db\Provider;
	use OCP\EventDispatcher\Event;

	class UserObtainedTokenEvent extends Event {
		public function __construct(
			private string $userId,
			private ?array $oldToken,
			private array $newToken,
			private Provider $provider,
			private array $discovery,
		) {
			parent::__construct();
		}

		public function getUserId(): string {
			return $this->userId;
		}

		public function getOldToken(): ?array {
			return $this->oldToken;
		}

		public function getNewToken(): array {
			return $this->newToken;
		}

		public function getProvider(): Provider {
			return $this->provider;
		}

		public function getDiscovery(): array {
			return $this->discovery;
		}
	}
}
