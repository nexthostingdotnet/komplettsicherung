<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Lauf\Stoppuhr;

/**
 * Hält die Dateisperre, die jeder Lauf dieser App während seiner Arbeit hat (Lauf\Vermietung). Ein Prozess, der beim Tauschen noch sichert,
 * schriebe halb die alte, halb die neue Nextcloud ans Ziel. Der Wartungsmodus hält nur neue Prozesse ab. Kommt ohne Nextcloud aus.
 */
final class Laufsperre {
	/** @var resource|null */
	private $datei = null;

	/**
	 * @param int $warten höchstens so viele Sekunden
	 * @param callable(): void|null $melden einmal, wenn gewartet werden muss
	 * @throws GanzFehler SICHERUNG_LAEUFT
	 */
	public function nehmen(string $datenordner, string $instanz, int $warten = 0, ?callable $melden = null): void {
		$ordner = $datenordner . '/appdata_' . $instanz . '/komplettsicherung/arbeit';
		$h = is_dir($ordner) ? @fopen($ordner . '/lauf.sperre', 'ce') : false;
		if ($h === false) {
			// Kein Arbeitsordner: Hier ist noch nie etwas gelaufen
			return;
		}
		$seit = new Stoppuhr();
		while (!flock($h, LOCK_EX | LOCK_NB)) {
			if ($seit->vergangen() >= $warten) {
				fclose($h);
				throw new GanzFehler(GanzFehler::SICHERUNG_LAEUFT);
			}
			if ($melden !== null) {
				$melden();
				$melden = null;
			}
			sleep(1);
		}
		$this->datei = $h;
	}

	public function freigeben(): void {
		if ($this->datei !== null) {
			$h = $this->datei;
			$this->datei = null;
			fclose($h);
		}
	}
}
