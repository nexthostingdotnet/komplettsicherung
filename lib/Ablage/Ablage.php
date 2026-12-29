<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Krypto\Blockkrypto;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Eine geöffnete Ablage: Ziel und Schlüssel. */
final class Ablage {
	public readonly Blockkrypto $krypto;
	private Umschlag $umschlag;

	public function __construct(
		public readonly string $id,
		public readonly Speicherziel $ziel,
		private Hauptschluessel $haupt,
	) {
		$this->krypto = new Blockkrypto($haupt);
		$this->umschlag = new Umschlag($haupt);
	}

	public function haupt(): Hauptschluessel {
		return $this->haupt;
	}

	/**
	 * Ganze Datei lesen, aber nie mehr als erlaubt: Die Größe nennt das Ziel, und dem Ziel wird nicht vertraut.
	 *
	 * @throws AblageFehler|ZielFehler
	 */
	public function lesen(string $name, int $hoechstens): string {
		return self::begrenztLesen($this->ziel, $name, $hoechstens);
	}

	/** @throws AblageFehler|ZielFehler */
	public static function begrenztLesen(Speicherziel $ziel, string $name, int $hoechstens): string {
		$groesse = $ziel->groesse($name);
		if ($groesse === null) {
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, $name);
		}
		if ($groesse < 1 || $groesse > $hoechstens) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $name);
		}
		try {
			return $ziel->lesenTeil($name, 0, $groesse);
		} catch (ZielFehler $e) {
			// Eben noch da: ein anderer Server hat zum Beispiel gerade seine Sperre entfernt
			throw $e->getMessage() === ZielFehler::FEHLT ? new AblageFehler(AblageFehler::BLOCK_FEHLT, $name, $e) : $e;
		}
	}

	/** @param Umschlag::* $zweck */
	public function verschliessen(string $zweck, string $name, string $klartext): string {
		return $this->umschlag->schliessen($zweck, $name, $klartext);
	}

	/**
	 * @param Umschlag::* $zweck
	 * @throws AblageFehler
	 */
	public function oeffnen(string $zweck, string $name, string $daten, int $hoechstens): string {
		return $this->umschlag->oeffnen($zweck, $name, $daten, $hoechstens);
	}
}
