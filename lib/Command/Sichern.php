<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @psalm-api */
class Sichern extends Grundbefehl {
	public function __construct(
		IFactory $sprachen,
		private Laufdienst $dienst,
		private Laufablage $laeufe,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:sichern')
			->setDescription($this->l->t('Back up the whole Nextcloud now, or continue an unfinished backup'))
			->addOption('voll', null, InputOption::VALUE_NONE, $this->l->t('Read all files again, even unchanged ones'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		$offen = $this->laeufe->offen();
		$id = $offen !== null && $offen['aufgabe'] === Laufablage::SICHERN ? $offen['id'] : $this->dienst->sichern('occ', $input->getOption('voll') === true);
		$aus = $this->begleiten($this->dienst, $this->laeufe, $id, $output);
		if ($aus !== self::SUCCESS) {
			return $aus;
		}
		$e = $this->laeufe->lesen($id)['ergebnis'] ?? [];
		$z = Zeile::feld($e, 'zaehler');
		$output->writeln($this->l->t('Backup %1$s: %2$s files, %3$s. Newly read: %4$s files. Newly stored: %5$s.', [
			Zeile::str($e, 'stand'), (string)Zeile::int($z, 'dateien'), self::groesse(Zeile::int($z, 'bytes')), (string)Zeile::int($z, 'gelesen'), self::groesse(Zeile::int($e, 'neu_bytes')),
		]));
		if (!Zeile::bool($e, 'vollstaendig')) {
			$output->writeln('<comment>' . $this->l->t('The backup is not complete. The overview lists what could not be read.') . '</comment>');
		}
		foreach (Zeile::texte($e, 'hinweise') as $h) {
			$output->writeln('<comment>' . Fehlertext::text($this->l, $h) . '</comment>');
		}
		if (Zeile::int($e, 'pruefung_fehler') > 0) {
			$output->writeln('<error>' . $this->l->t('The check of the storage found errors: %1$s', [(string)Zeile::int($e, 'pruefung_fehler')]) . '</error>');
			return self::FAILURE;
		}
		return self::SUCCESS;
	}
}
