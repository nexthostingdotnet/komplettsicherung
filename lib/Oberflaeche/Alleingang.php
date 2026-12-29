<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCP\IAppConfig;

/**
 * Speicher oder Schlüssel ändern, ohne dass eine Sicherung oder Rückholung mittendrin ihr Ziel verliert. Gilt für alles, was das
 * gespeicherte Ziel schreibt oder löscht, auch über Nexthosting.
 */
class Alleingang {
	private bool $drin = false;

	public function __construct(
		private Vermietung $miete,
		private Laufablage $laeufe,
		private Auftraege $ganz,
		private IAppConfig $config,
	) {
	}

	/**
	 * Darf verschachtelt werden.
	 *
	 * @template T
	 * @param \Closure(): T $tun
	 * @return T
	 * @throws LaufFehler BELEGT, wenn eine Sicherung oder Rückholung läuft oder auf den nächsten Schritt wartet
	 */
	public function tun(\Closure $tun): mixed {
		if ($this->drin) {
			return $tun();
		}
		if (!$this->miete->nehmen()) {
			throw new LaufFehler(LaufFehler::BELEGT);
		}
		$this->drin = true;
		try {
			if ($this->laeufe->offen() !== null || $this->ganzeRueckholung()) {
				throw new LaufFehler(LaufFehler::BELEGT);
			}
			// Was vorher gelesen wurde, kann eine andere Anfrage inzwischen geändert haben
			$this->config->clearCache();
			return $tun();
		} finally {
			$this->drin = false;
			$this->miete->freigeben();
		}
	}

	/** Wartet, läuft oder hängt eine Rückholung der ganzen Nextcloud? Dieselbe Bedingung wie beschaeftigt() in src/logik.ts. */
	private function ganzeRueckholung(): bool {
		try {
			$l = $this->ganz->lage();
		} catch (GanzFehler|DatenbankFehler) {
			// Protokoll unlesbar: Damit beginnt auch kein wartender Auftrag, und trennen muss trotzdem gehen
			return false;
		}
		return $l['wartet'] || $l['arbeitet'] || Umschalter::offen($l['zustand']);
	}
}
