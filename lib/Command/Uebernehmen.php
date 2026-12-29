<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dieser Server führt die Sicherungen in der verbundenen Ablage weiter.
 *
 * @psalm-api
 */
class Uebernehmen extends Grundbefehl {
	public function __construct(
		IFactory $sprachen,
		private AblageDienst $dienst,
		private Besitzwechsel $besitz,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:uebernehmen')
			->setDescription($this->l->t('Take over the backups in the connected storage folder, for example after moving to a new server'))
			->addOption('bestaetigen', null, InputOption::VALUE_REQUIRED, $this->l->t('Really take over, with the value that the command shows without this option. The other server then stops making backups there.'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		if (!$this->dienst->eingerichtet()) {
			throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		}
		/** @var mixed $gesehen */
		$gesehen = $input->getOption('bestaetigen');
		$anderer = $this->besitz->noetig();
		if ($anderer === null && $gesehen === null) {
			$output->writeln($this->l->t('This server already makes the backups in this storage folder.'));
			return self::SUCCESS;
		}
		if (!is_string($gesehen) || $gesehen === '') {
			$output->writeln(Fehlertext::uebernahmeFolgen($this->l, $anderer['name'] ?? ''));
			$output->writeln($this->l->t('To continue, add: %1$s', ['--bestaetigen=' . $this->dienst->besitzstand()]));
			return self::INVALID;
		}
		$this->besitz->bestaetigen($gesehen);
		$output->writeln('<info>' . $this->l->t('This server now makes the backups in this storage folder. The next backup reads all files once.') . '</info>');
		return self::SUCCESS;
	}
}
