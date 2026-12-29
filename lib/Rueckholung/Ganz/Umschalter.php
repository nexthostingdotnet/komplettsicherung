<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\Feld;
use OCA\Komplettsicherung\Datenbank\Fremdschluessel;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;

/**
 * Der Teil der Rückholung, der die laufende Nextcloud wirklich verändert: Ordner, Datenbank und config.php tauschen, und
 * alles wieder zurück. Braucht nur das Protokoll, die config.php und eine Datenbankverbindung und läuft deshalb auch aus
 * rettung.php, wenn Nextcloud selbst nicht mehr startet.
 *
 * Zustände: vorbereiten → bereit → umschalten → umgeschaltet → fertig; zurueck → zurueckgenommen.
 *
 * @psalm-import-type Tausch from Ordnertausch
 */
final class Umschalter {
	public const VORBEREITEN = 'vorbereiten';
	public const BEREIT = 'bereit';
	public const UMSCHALTEN = 'umschalten';
	public const UMGESCHALTET = 'umgeschaltet';
	public const FERTIG = 'fertig';
	public const ZURUECK = 'zurueck';
	public const ZURUECKGENOMMEN = 'zurueckgenommen';

	/**
	 * @param \Closure(string): void $melden Name des Schritts, der gerade begonnen hat
	 * @param \Closure(): void $trennen schließt die Datenbankverbindung von Nextcloud
	 */
	public function __construct(
		private VerbindungFabrik $fabrik,
		private KonfigDatei $konfig,
		private Protokoll $protokoll,
		private \Closure $melden,
		private \Closure $trennen,
	) {
	}

	/** Offen, also weder fertig noch zurückgenommen? */
	public static function offen(string $zustand): bool {
		return !in_array($zustand, ['', self::FERTIG, self::ZURUECKGENOMMEN], true);
	}

	public function hin(): void {
		$this->protokoll->merken(['zustand' => self::UMSCHALTEN]);
		foreach ($this->tausche() as $i => $t) {
			($this->melden)('tausch_ordner_' . $i);
			Ordnertausch::hin($t);
		}
		($this->melden)('tausch_datenbank');
		($this->trennen)();
		$this->ort()->umschalten($this->fremd('fremd_neu'));
		($this->melden)('tausch_konfiguration');
		$this->konfig->schreiben($this->protokoll->lesen('config-neu.php') ?? throw new GanzFehler(GanzFehler::PROTOKOLL));
		($this->melden)('umgeschaltet');
		$this->protokoll->merken(['zustand' => self::UMGESCHALTET]);
	}

	/** Nach dem Umschalten: Wartungsmodus aus, vorbereitete Ordner weg */
	public function beenden(): void {
		($this->melden)('beenden');
		foreach ($this->tausche() as $t) {
			Ordnertausch::loeschen($t['neu']);
		}
		$this->konfig->wartung(false);
		$this->protokoll->entfernen('config-neu.php');
		$this->protokoll->merken(['zustand' => self::FERTIG, 'beendet' => time()]);
		($this->melden)('fertig');
	}

	/**
	 * Alles wieder wie vor der Rückholung, von jedem Zustand aus
	 *
	 * @return string|null Ordner mit den zurückgenommenen Dateien, wenn schon damit gearbeitet wurde
	 */
	public function zurueck(): ?string {
		$zustand = $this->protokoll->text('zustand');
		if ($zustand === '' || $zustand === self::ZURUECKGENOMMEN) {
			throw new GanzFehler(GanzFehler::KEINE_OFFEN);
		}
		$benutzt = $zustand === self::FERTIG || ($this->protokoll->alles()['benutzt'] ?? false) === true;
		if ($zustand !== self::ZURUECK) {
			$getauscht = in_array($zustand, [self::UMSCHALTEN, self::UMGESCHALTET, self::FERTIG], true);
			$this->protokoll->merken(['zustand' => self::ZURUECK, 'getauscht' => $getauscht, 'benutzt' => $benutzt]);
		}
		// Erst nach dem Eintrag: Nach einem Abbruch dazwischen bliebe der Wartungsmodus sonst an, und niemand wüsste, warum
		$this->konfig->wartung(true);
		$getauscht = ($this->protokoll->alles()['getauscht'] ?? false) === true;
		($this->melden)('zurueck_datenbank');
		($this->trennen)();
		if ($this->protokoll->feld('db_neu') !== []) {
			$this->ort()->zurueck($getauscht ? $this->fremd('fremd_alt') : []);
		}
		if ($getauscht) {
			foreach (array_reverse($this->tausche()) as $i => $t) {
				($this->melden)('zurueck_ordner_' . $i);
				Ordnertausch::zurueck($t);
			}
		}
		($this->melden)('zurueck_konfiguration');
		$this->konfig->schreiben($this->protokoll->lesen('config-vorher.php') ?? throw new GanzFehler(GanzFehler::PROTOKOLL));
		$bleibt = null;
		foreach ($this->protokoll->texte('ordner_neu') as $i => $o) {
			if ($i === 0 && $benutzt && Ordnertausch::gibt($o)) {
				$bleibt = $o;
			} else {
				Ordnertausch::loeschen($o);
			}
		}
		$this->protokoll->merken(['zustand' => self::ZURUECKGENOMMEN, 'beendet' => time()]);
		$this->protokoll->entfernen('config-neu.php');
		$this->protokoll->entfernen('config-vorher.php');
		($this->melden)('zurueckgenommen');
		return $bleibt;
	}

	/** Sicherheitskopien löschen; danach gibt es kein Zurück mehr */
	public function aufraeumen(): void {
		if ($this->protokoll->text('zustand') !== self::FERTIG) {
			throw new GanzFehler(Umschalter::offen($this->protokoll->text('zustand')) ? GanzFehler::OFFEN : GanzFehler::KEINE_OFFEN);
		}
		$this->ort()->kopieLoeschen();
		foreach ($this->tausche() as $t) {
			Ordnertausch::loeschen($t['vorher']);
		}
		$this->protokoll->entfernen('config-vorher.php');
		$this->protokoll->anfangen(['zustand' => '']);
	}

	private function ort(): Einspielort {
		return Einspielort::fuer($this->fabrik, $this->protokoll->text('lauf'), $this->protokoll->texte('db_neu'), $this->protokoll->texte('db_alt'));
	}

	/** @return list<Tausch> */
	private function tausche(): array {
		$namen = static fn (array $a, string $k): array => array_map(static fn (string $n): string => (string)base64_decode($n, true), Feld::texte($a, $k));
		$aus = [];
		foreach (Feld::felder(['t' => $this->protokoll->feld('tausche')], 't') as $t) {
			$aus[] = ['ziel' => Feld::text($t, 'ziel'), 'neu' => Feld::text($t, 'neu'), 'vorher' => Feld::text($t, 'vorher'),
				'namen_alt' => $namen($t, 'namen_alt'), 'namen_neu' => $namen($t, 'namen_neu')];
		}
		return $aus;
	}

	/** @return array<string, list<Fremdschluessel>> */
	private function fremd(string $k): array {
		$aus = [];
		$alle = $this->protokoll->feld($k);
		foreach (array_keys($alle) as $t) {
			$aus[(string)$t] = array_map(static fn (array $f): Fremdschluessel => Fremdschluessel::ausArray($f), Feld::felder($alle, (string)$t));
		}
		return $aus;
	}
}
