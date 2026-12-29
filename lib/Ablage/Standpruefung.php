<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Liegt alles, was dieser eine Stand braucht, jetzt am Ziel, und zwar in der richtigen Größe? Vor einer Rückholung der ganzen Nextcloud reicht es nicht,
 * was dieser Server darüber zu wissen glaubt: Seit der letzten Prüfung kann etwas verschwunden sein. Liest die Auflistung und die Verzeichnisse des
 * Stands, keine Dateien. Gekippte Bits findet erst der Prüfwert beim Lesen.
 */
class Standpruefung {
	public function __construct(
		private AblageDienst $dienst,
		private Verzeichnis $verzeichnis,
		private Pruefung $pruefung,
		private Verweisgang $gang,
		private Blockregister $register,
		private Schaden $schaden,
		private Konfig $konfig,
		private Aufraeumer $aufraeumer,
	) {
	}

	/**
	 * Die Laufsperre muss schon gehalten sein. Das Ergebnis steht danach auch in Konfig::standBeschaedigt().
	 *
	 * @param array<string, mixed> $stand
	 * @return bool true = es fehlt etwas
	 * @throws ZielFehler wenn der Speicher keine Auskunft gibt
	 */
	public function fehltEtwas(string $id, array $stand): bool {
		$fehlt = $this->durchgang($id, $stand);
		if ($fehlt && !$this->dienst->besitzBelegt()) {
			// Der Server, der hier sichert, kann eben erst umgepackt haben: Dann kennt dieser noch den alten Ort. Mit frischem Verzeichnis noch einmal
			$this->register->neuAufbauen();
			$fehlt = $this->durchgang($id, $stand);
		}
		return $fehlt;
	}

	/** @param array<string, mixed> $stand */
	private function durchgang(string $id, array $stand): bool {
		$ohne = new Zeitbudget(null);
		do {
			// Zuerst das Verzeichnis: Was es nicht kennt, vermisst die Auflistung auch nicht
			$fertig = $this->verzeichnis->laden($ohne);
		} while (!$fertig);
		$liste = [];
		do {
			$r = $this->pruefung->auflisten($liste);
			$liste = $r['stand'];
		} while (!$r['fertig']);

		$this->konfig->auffrischen();
		// Was nur zum Löschen ansteht, ist noch da und kommt mit zurück. Das nächste Aufräumen entscheidet neu
		$this->aufraeumer->vonVorn();
		$unklar = $this->konfig->standBeschaedigt($id) !== false;
		// Marken von früher können aus der Zeit vor dem Schaden stammen. Ist keiner bekannt, gelten sie
		$epoche = $unklar ? $this->konfig->neueEpoche() : $this->konfig->epoche();
		$fehlt = false;
		do {
			$g = $this->gang->markieren($stand, $epoche, $ohne);
			$fehlt = $fehlt || $g['fehlend'] > 0;
		} while (!$g['fertig']);
		if ($fehlt && !$this->konfig->schadenOffen()) {
			// Weder in der Auflistung noch beim Lesen aufgefallen: Das Verzeichnis kennt einen Block nicht, den der Stand nennt
			$this->schaden->melden();
		}
		if ($fehlt || $unklar) {
			$this->konfig->standBeschaedigtMerken($id, $fehlt);
		}
		return $fehlt;
	}
}
