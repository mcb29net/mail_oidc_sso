<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Command;

use OCA\MailOidcSso\Service\ConfigurationCheck;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command {
	public function __construct(
		private ConfigurationCheck $check,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mail_oidc_sso:check')
			->setDescription('Verify the configuration of user_oidc, Mail and Stalwart');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$problems = $this->check->run();
		foreach ($problems as $problem) {
			$output->writeln("<error>$problem</error>");
		}
		if ($problems !== []) {
			return self::FAILURE;
		}
		$output->writeln('<info>Configuration OK</info>');
		return self::SUCCESS;
	}
}
