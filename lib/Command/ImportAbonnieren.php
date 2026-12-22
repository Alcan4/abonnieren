<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Command;

use OCA\Filebell\Service\AbonnierenImport;
use OCP\App\IAppManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ImportAbonnieren extends Command {
	public function __construct(
		private AbonnierenImport $import,
		private IAppManager $apps,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('filebell:import-abonnieren')
			->setDescription('Copy all subscriptions of the app Abonnieren to Filebell')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count, change nothing')
			->addOption('overwrite', null, InputOption::VALUE_NONE, 'Replace rules that already exist in Filebell');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->import->isAvailable()) {
			$output->writeln('<error>There is no data of Abonnieren in this database.</error>');
			return self::FAILURE;
		}
		$dryRun = (bool)$input->getOption('dry-run');
		$counts = $this->import->run($dryRun, (bool)$input->getOption('overwrite'));
		$output->writeln(sprintf(
			'%s: %d. Already in Filebell: %d. Skipped because the account is gone or nothing was selected: %d.',
			$dryRun ? 'Would import' : 'Imported', $counts['imported'], $counts['existing'], $counts['skipped'],
		));
		if ($this->apps->isEnabledForAnyone('abonnieren')) {
			$output->writeln('<comment>Abonnieren is still enabled. Until you disable it, everybody hears about each event twice:</comment>');
			$output->writeln('  occ app:disable abonnieren');
		}
		return self::SUCCESS;
	}
}
