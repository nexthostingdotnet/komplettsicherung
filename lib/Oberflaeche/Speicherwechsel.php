<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Nachliste;
use OCA\Komplettsicherung\Nexthosting\Verwaltung;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielpruefung;

/**
 * Speicher einrichten, wechseln und trennen. Immer in dieser Reihenfolge: ausprobieren, Ablage anlegen oder öffnen, erst dann
 * speichern. Geht etwas schief, sichert die Nextcloud weiter dorthin, wo sie es bisher tat.
 *
 * @psalm-import-type Schritt from Zielpruefung
 * @psalm-type Einrichtungsergebnis = array{
 *     gut: bool,
 *     schritte: list<Schritt>,
 *     gefunden: array{angelegt: int, passwort: bool}|null,
 *     leer: bool,
 *     schluessel: string|null
 * }
 */
class Speicherwechsel {
	public function __construct(
		private ZielFabrik $ziele,
		private Zielpruefung $pruefung,
		private AblageDienst $dienst,
		private Einrichtung $einrichtung,
		private Laufablage $laeufe,
		private Alleingang $allein,
		private Luecken $luecken,
		private Nachliste $nachliste,
		private Nextcloudpfade $pfade,
		private Verwaltung $nexthosting,
	) {
	}

	/**
	 * Speicher prüfen und übernehmen.
	 *
	 * @param array<array-key, mixed> $werte
	 * @param bool $neu dort neu anfangen, auch wenn diese Nextcloud schon woanders sichert
	 * @return Einrichtungsergebnis gefunden: dort liegt eine andere Sicherung, siehe verbinden(). leer: dort liegt nichts, aber neu ist nicht gesetzt
	 * @throws AblageFehler|ZielFehler|LaufFehler
	 */
	public function einrichten(string $art, #[\SensitiveParameter] array $werte, bool $neu): array {
		return $this->allein->tun(function () use ($art, $werte, $neu): array {
			$p = $this->pruefung->pruefen($this->ziele->entwurf($art, $werte));
			$aus = ['gut' => $p['gut'], 'schritte' => $p['schritte'], 'gefunden' => null, 'leer' => false, 'schluessel' => null];
			if (!$p['gut']) {
				return $aus;
			}
			$dort = $this->dienst->erkennen($this->ziele->entwurf($art, $werte));
			if ($dort !== null && !$dort['eigene']) {
				return ['gefunden' => ['angelegt' => $dort['angelegt'], 'passwort' => $dort['passwort']]] + $aus;
			}
			if ($dort === null) {
				if ($this->dienst->eingerichtet() && !$neu) {
					return ['leer' => true] + $aus;
				}
				$aus['schluessel'] = $this->dienst->anlegen($this->ziele->entwurf($art, $werte));
			}
			$this->ziele->speichern($art, $werte);
			$this->uebernommen($aus['schluessel']);
			return $aus;
		});
	}

	/**
	 * Was liegt im gespeicherten Speicher? Nach „Mit Nexthosting verbinden“ ist er schon eingetragen, aber noch leer oder fremd.
	 *
	 * @return array{gefunden: array{angelegt: int, passwort: bool}|null, leer: bool}
	 * @throws AblageFehler|ZielFehler
	 */
	public function erkennen(): array {
		$dort = $this->dienst->erkennen();
		if ($dort !== null && $dort['eigene']) {
			$this->einrichtung->zielMerken();
			return ['gefunden' => null, 'leer' => false];
		}
		return ['gefunden' => $dort === null ? null : ['angelegt' => $dort['angelegt'], 'passwort' => $dort['passwort']], 'leer' => $dort === null];
	}

	/**
	 * Im gespeicherten Speicher neu anfangen.
	 *
	 * @return string Notfallschlüssel, nur dieses eine Mal
	 * @throws AblageFehler|ZielFehler|LaufFehler
	 */
	public function anlegen(): string {
		return $this->allein->tun(function (): string {
			$schluessel = $this->dienst->anlegen();
			$this->uebernommen($schluessel);
			return $schluessel;
		});
	}

	/**
	 * Eine vorhandene Sicherung öffnen.
	 *
	 * @param array<array-key, mixed>|null $werte mit $art: neuer Speicher; null = der gespeicherte
	 * @throws AblageFehler SCHLUESSEL, wenn Schlüssel oder Passwort nicht passen
	 * @throws ZielFehler|LaufFehler
	 */
	public function verbinden(#[\SensitiveParameter] string $geheim, bool $passwort, ?string $art, #[\SensitiveParameter] ?array $werte): void {
		$this->allein->tun(function () use ($geheim, $passwort, $art, $werte): null {
			$this->dienst->verbinden($geheim, $passwort, $art === null || $werte === null ? null : $this->ziele->entwurf($art, $werte));
			if ($art !== null && $werte !== null) {
				$this->ziele->speichern($art, $werte);
			}
			$this->einrichtung->frageLoeschen();
			$this->neueAblage();
			$this->uebernommen(null);
			return null;
		});
	}

	/** Wie beim neuen Schlüssel: Schreibt gerade ein Lauf kopf.json zurück, ginge eine der beiden Änderungen verloren. null = Passwort entfernen */
	public function passwort(#[\SensitiveParameter] ?string $passwort): void {
		$this->allein->tun(function () use ($passwort): null {
			$this->dienst->passwortSetzen($passwort);
			return null;
		});
	}

	/** Neuer Notfallschlüssel; der alte gilt sofort nicht mehr. */
	public function schluesselNeu(): string {
		return $this->allein->tun(function (): string {
			$schluessel = $this->dienst->notfallNeu();
			$this->einrichtung->frageStellen($schluessel);
			return $schluessel;
		});
	}

	/**
	 * Zugangsdaten, Schlüssel und Verlauf auf diesem Server löschen, wie „occ komplettsicherung:entfernen“. Am Speicher bleibt alles.
	 * Ein Zugang von Nexthosting, der noch auf ein Ja wartet, wird dort widerrufen: Hier kennt ihn danach niemand mehr.
	 */
	public function trennen(): void {
		$wartend = $this->allein->tun(function (): ?array {
			$wartend = $this->nexthosting->wartend();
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
			return $wartend;
		});
		if ($wartend !== null) {
			// Erst jetzt: Antwortet der Shop nicht, ist hier trotzdem schon alles gelöscht
			$this->nexthosting->widerrufen($wartend);
		}
	}

	/** Die bisherigen Stände liegen woanders. Sonst meldet die nächste Prüfung sie als verschwunden. */
	private function neueAblage(): void {
		$this->laeufe->standWeg($this->laeufe->bekannteStaende());
		$this->einrichtung->neueAblage();
	}

	private function uebernommen(#[\SensitiveParameter] ?string $schluessel): void {
		$this->dienst->schliessen();
		$this->einrichtung->zielMerken();
		if ($schluessel !== null) {
			$this->neueAblage();
			$this->einrichtung->frageStellen($schluessel);
		}
	}
}
