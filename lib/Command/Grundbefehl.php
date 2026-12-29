<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Command;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Gemeinsames der occ-Befehle: Texte, Fehler als Satz statt Stapelspur, einen Lauf bis zum Ende begleiten. */
abstract class Grundbefehl extends Command {
	protected IL10N $l;

	public function __construct(IFactory $sprachen) {
		// Vor dem Eltern-Konstruktor, weil configure() die Texte braucht
		$this->l = $sprachen->get(Application::APP_ID);
		parent::__construct();
	}

	abstract protected function ausfuehren(InputInterface $input, OutputInterface $output): int;

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			return $this->ausfuehren($input, $output);
		} catch (LaufFehler|ZielFehler|AblageFehler $e) {
			$output->writeln('<error>' . Fehlertext::text($this->l, $e->getMessage()) . '</error> [' . $e->getMessage() . ']');
			return self::FAILURE;
		}
	}

	/** Bis zum Ende ausführen, Pausen nach vorübergehenden Fehlern abwarten */
	protected function begleiten(Laufdienst $dienst, Laufablage $laeufe, int $id, OutputInterface $output): int {
		$gezeigt = '';
		while (true) {
			$lauf = $laeufe->lesen($id);
			if ($lauf === null) {
				return self::FAILURE;
			}
			if ($lauf['beendet'] !== null) {
				break;
			}
			if ($lauf['fehler'] !== null && $lauf['naechster'] > time()) {
				if ($gezeigt !== $lauf['fehler'] . $lauf['versuche']) {
					$gezeigt = $lauf['fehler'] . $lauf['versuche'];
					$output->writeln(Fehlertext::text($this->l, $lauf['fehler']) . ' ' . $this->l->t('Next attempt in %1$s seconds.', [(string)($lauf['naechster'] - time())]));
				}
				sleep(max(1, min(10, $lauf['naechster'] - time())));
				continue;
			}
			if (!$dienst->weiter(new Zeitbudget(null))) {
				// Der Hintergrundjob arbeitet gerade daran
				sleep(2);
			}
		}
		if ($lauf['zustand'] !== Laufablage::FERTIG) {
			$output->writeln('<error>' . Fehlertext::text($this->l, $lauf['fehler'] ?? '') . '</error> [' . ($lauf['fehler'] ?? '') . ']');
			return self::FAILURE;
		}
		return self::SUCCESS;
	}

	protected static function groesse(int $bytes): string {
		$i = 0;
		$z = (float)$bytes;
		while ($z >= 1024 && $i < 4) {
			$z /= 1024;
			$i++;
		}
		return round($z, $i === 0 ? 0 : 1) . ' ' . ['B', 'KB', 'MB', 'GB', 'TB'][$i];
	}

	protected static function zeit(int $t): string {
		return date('Y-m-d H:i', $t);
	}
}
