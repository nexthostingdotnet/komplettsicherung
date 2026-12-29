<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Nachliste;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Entfernt Schlüssel, Zugangsdaten, Verlauf und Arbeitsdateien von diesem Server. Am Ziel wird nichts gelöscht.
 *
 * @psalm-api
 */
class Entfernen extends Grundbefehl {
	public function __construct(
		IFactory $sprachen,
		private AblageDienst $dienst,
		private Laufablage $laeufe,
		private Luecken $luecken,
		private Nachliste $nachliste,
		private Vermietung $miete,
		private Nextcloudpfade $pfade,
		private ZielFabrik $ziele,
		private Einrichtung $einrichtung,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:entfernen')
			->setDescription($this->l->t('Remove the keys, the storage credentials and the history of the backups from this server. The backups in the storage are kept.'))
			->addOption('bestaetigen', null, InputOption::VALUE_NONE, $this->l->t('Really remove. Without the recovery key nobody can open the backups after that.'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('bestaetigen') !== true) {
			$output->writeln($this->l->t('This removes the keys and the storage credentials of the backups from this server. Without the recovery key nobody can open the backups after that. Add --bestaetigen to continue.'));
			return self::INVALID;
		}
		if (!$this->miete->nehmen()) {
			throw new LaufFehler(LaufFehler::BELEGT);
		}
		try {
			$this->laeufe->leeren();
			$this->luecken->leeren();
			$this->nachliste->leeren();
			$this->dienst->vergessen();
			$this->ziele->vergessen();
			$this->einrichtung->vergessen();
			$ordner = $this->pfade->arbeitsordner();
			$dateien = @scandir($ordner);
			foreach ($dateien === false ? [] : $dateien as $datei) {
				if ($datei !== 'lauf.sperre' && is_file($ordner . '/' . $datei)) {
					@unlink($ordner . '/' . $datei);
				}
			}
		} finally {
			$this->miete->freigeben();
		}
		$output->writeln($this->l->t('Removed. The backups in the storage are unchanged.'));
		return self::SUCCESS;
	}
}
