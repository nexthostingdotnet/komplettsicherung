<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ komplettsicherung:verbinden – beginnt eine Kopplung und zeigt die Adresse für den Browser. Weil hier kein Browser und kein
 * Nutzer bekannt ist, muss ein Admin sie danach in der Verwaltung bestätigen.
 *
 * @psalm-api
 */
class VerbindenBefehl extends Command {
	private IL10N $l;

	public function __construct(
		IFactory $sprachen,
		private Verbinden $verbinden,
		private Fehlertexte $texte,
	) {
		// Vor dem Eltern-Konstruktor, weil configure() die Texte braucht
		$this->l = $sprachen->get(Application::APP_ID);
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:verbinden')
			->setDescription($this->l->t('Connect this Nextcloud to storage from Nexthosting'));
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$adresse = $this->verbinden->starten('', '');
		} catch (NexthostingFehler $e) {
			$output->writeln('<error>' . $this->texte->text($e->getMessage()) . '</error> [' . $e->getMessage() . ']');
			return self::FAILURE;
		}
		$output->writeln($this->l->t('Open this address in your browser and follow the steps there:'));
		$output->writeln($adresse, OutputInterface::OUTPUT_RAW);
		$output->writeln($this->l->t('After that you are sent to this address. Sign in there as an administrator and confirm the connection:'));
		$output->writeln($this->verbinden->rueckadresse(), OutputInterface::OUTPUT_RAW);
		return self::SUCCESS;
	}
}
