<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Rueckholung\Dateien\Rueckhollauf;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @psalm-api */
class Holen extends Grundbefehl {
	public function __construct(
		IFactory $sprachen,
		private Laufdienst $dienst,
		private Laufablage $laeufe,
	) {
		parent::__construct($sprachen);
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('komplettsicherung:holen')
			->setDescription($this->l->t('Restore files, folders or all files of a user from a backup'))
			->addArgument('stand', InputArgument::REQUIRED, $this->l->t('Backup, as shown by komplettsicherung:liste'))
			->addArgument('pfade', InputArgument::REQUIRED | InputArgument::IS_ARRAY, $this->l->t('Paths in the backup, e.g. daten/alice/files/Photos, or daten/alice for all files of a user'))
			->addOption('nutzer', null, InputOption::VALUE_REQUIRED, $this->l->t('Restore into a new folder of this user instead of the owner'))
			->addOption('ersetzen', null, InputOption::VALUE_NONE, $this->l->t('Restore to the original place and replace existing files. Without this option a new folder is created.'));
	}

	#[\Override]
	protected function ausfuehren(InputInterface $input, OutputInterface $output): int {
		/** @var mixed $stand */
		$stand = $input->getArgument('stand');
		$pfade = Zeile::texte(['p' => $input->getArgument('pfade')], 'p');
		/** @var mixed $nutzer */
		$nutzer = $input->getOption('nutzer');
		try {
			$id = $this->dienst->holen(is_string($stand) ? $stand : '', $pfade, $input->getOption('ersetzen') === true ? Rueckhollauf::ORT : Rueckhollauf::NEU, is_string($nutzer) ? $nutzer : null, 'occ');
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>' . match ($e->getMessage()) {
				'nutzer_fehlt' => $this->l->t('This path belongs to no user. Restore it into a folder of a user with --nutzer.'),
				'nutzer_unbekannt' => $this->l->t('This user does not exist here.'),
				'nutzer_ausserhalb' => $this->l->t('The home folder of this user is outside the data directory.'),
				default => $this->l->t('Backup or path is not valid.'),
			} . '</error>');
			return self::INVALID;
		}
		$aus = $this->begleiten($this->dienst, $this->laeufe, $id, $output);
		$lauf = $this->laeufe->lesen($id);
		if (($lauf['fehler'] ?? null) === LaufFehler::KEIN_STAND) {
			$output->writeln($this->l->t('To see all backups with their IDs, run: occ %1$s', ['komplettsicherung:liste']));
			return $aus;
		}
		$e = $lauf['ergebnis'] ?? [];
		$z = Zeile::feld($e, 'zaehler');
		$output->writeln($this->l->t('Restored: %1$s files, %2$s', [(string)Zeile::int($z, 'dateien'), self::groesse(Zeile::int($z, 'bytes'))]));
		/** @var mixed $name */
		foreach (Zeile::feld($e, 'ordner') as $uid => $name) {
			$output->writeln($this->l->t('Folder for %1$s: %2$s', [(string)$uid, is_string($name) ? $name : '']));
		}
		/** @var mixed $h */
		foreach (Zeile::feld($e, 'hinweise') as $h) {
			if (is_array($h)) {
				$aus = self::FAILURE;
				$output->writeln('<error>' . (Zeile::str($h, 'code') === Rueckhollauf::FEHLT
					? $this->l->n('%n path does not exist in this backup. Check the spelling, or try another backup:', '%n paths do not exist in this backup. Check the spelling, or try another backup:', Zeile::int($h, 'zahl'))
					: Fehlertext::holhinweis($this->l, Zeile::str($h, 'code'), Zeile::int($h, 'zahl'))) . '</error>');
				foreach (Zeile::texte($h, 'beispiele') as $b) {
					$output->writeln('  ' . \Symfony\Component\Console\Formatter\OutputFormatter::escape($b));
				}
			}
		}
		return $aus;
	}
}
