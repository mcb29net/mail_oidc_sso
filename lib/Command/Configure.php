<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Command;

use OCA\MailOidcSso\Service\Settings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

class Configure extends Command {
	public const PASSWORD_ENV = 'STALWART_SERVICE_PASSWORD';

	public function __construct(
		private Settings $settings,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mail_oidc_sso:configure')
			->setDescription('Set the Stalwart server and service account used for automatic sign-in')
			->setHelp('The password of the service account is asked for, or read from the environment variable ' . self::PASSWORD_ENV . '.')
			->addOption('url', null, InputOption::VALUE_REQUIRED, 'Stalwart base URL, for example https://mail.example.org')
			->addOption('service-account', null, InputOption::VALUE_REQUIRED, 'Address of the Stalwart service account')
			->addOption('login-provider', null, InputOption::VALUE_REQUIRED, 'Identifier of the user_oidc provider whose email addresses are trusted')
			->addOption('create-accounts', null, InputOption::VALUE_NONE, 'Create missing Stalwart accounts at login');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$url = rtrim((string)$input->getOption('url'), '/');
		$serviceAccount = (string)$input->getOption('service-account');
		$loginProvider = (string)$input->getOption('login-provider');
		if (!str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
			$output->writeln('<error>--url must be an https:// URL</error>');
			return self::INVALID;
		}
		if (str_contains($serviceAccount, '%') || filter_var($serviceAccount, FILTER_VALIDATE_EMAIL) === false) {
			$output->writeln('<error>--service-account must be an email address</error>');
			return self::INVALID;
		}
		if ($loginProvider === '') {
			$output->writeln('<error>--login-provider is required</error>');
			return self::INVALID;
		}
		$password = (string)getenv(self::PASSWORD_ENV);
		if ($password === '' && $input->isInteractive()) {
			$question = (new Question('Password of the service account: '))->setHidden(true);
			/** @var QuestionHelper $helper */
			$helper = $this->getHelper('question');
			$password = (string)$helper->ask($input, $output, $question);
		}
		if ($password === '') {
			$output->writeln('<error>The password of the service account is required</error>');
			return self::INVALID;
		}

		$this->settings->save($url, $serviceAccount, $password, $loginProvider, $input->getOption('create-accounts') === true);
		$output->writeln('<info>Saved. Run occ mail_oidc_sso:check to verify the configuration.</info>');
		return self::SUCCESS;
	}
}
