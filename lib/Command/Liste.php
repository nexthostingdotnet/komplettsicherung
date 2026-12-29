<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Db\Zeile;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @psalm-api */
class Liste extends Grundbefehl {
	public function __construct(
		IFactory $sprachen,
		private AblageDienst $dienst,
		private Staende $staende,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:liste')
			->setDescription($this->l->t('List all backups in the storage'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Output as JSON'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		try {
			$liste = $this->staende->liste();
		} finally {
			$this->dienst->schliessen();
		}
		if ($input->getOption('json') === true) {
			$output->writeln(json_encode($liste, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			return self::SUCCESS;
		}
		$t = new Table($output);
		$t->setHeaders([$this->l->t('Backup'), $this->l->t('Time'), $this->l->t('Files'), $this->l->t('Size'), $this->l->t('Complete'), 'Nextcloud']);
		foreach ($liste as $s) {
			$t->addRow([$s['id'], self::zeit($s['zeit']), $s['lesbar'] ? (string)Zeile::int($s['zaehler'], 'dateien') : '-', $s['lesbar'] ? self::groesse(Zeile::int($s['zaehler'], 'bytes')) : '-',
				match (true) {
					!$s['lesbar'] => $this->l->t('Unreadable'),
					$s['beschaedigt'] => $this->l->t('Damaged'),
					$s['ungeklaert'] => $this->l->t('Not checked'),
					$s['vollstaendig'] => $this->l->t('Yes'),
					default => $this->l->t('No'),
				}, $s['nextcloud_version']]);
		}
		$t->render();
		if (in_array(true, array_column($liste, 'ungeklaert'), true)) {
			$output->writeln($this->l->t('Data in the storage is missing or damaged. "Not checked" means: it is not clear yet whether this backup is affected. To find out, run: occ %1$s', ['komplettsicherung:pruefen']));
			$output->writeln($this->l->t('You can also restore right away. The backup you choose is checked before anything is changed.'));
		}
		return self::SUCCESS;
	}
}
