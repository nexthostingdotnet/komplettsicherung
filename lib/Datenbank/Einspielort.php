<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Der Platz, an dem die zurückgeholte Datenbank entsteht, bis sie vollständig und geprüft ist. Die laufende Datenbank
 * bleibt bis zum Umschalten unberührt; danach liegt sie unter anderem Namen als Sicherheitskopie daneben.
 *
 * Umschalten und Zurück lesen immer erst nach, was schon geschehen ist, und sind nach einem Abbruch wiederholbar.
 */
abstract class Einspielort {
	/**
	 * @param string $lauf acht Hex-Zeichen, eindeutig je Rückholung
	 * @param list<string> $neu Tabellen aus der Sicherung, Namen ohne Präfix
	 * @param list<string> $alt Tabellen, die jetzt da sind, Namen ohne Präfix
	 */
	public function __construct(
		protected VerbindungFabrik $fabrik,
		protected string $lauf,
		protected array $neu,
		protected array $alt,
	) {
		if (preg_match('/^[0-9a-f]{8}$/D', $lauf) !== 1) {
			throw new DatenbankFehler(DatenbankFehler::NAME, 'lauf');
		}
		foreach ([...$neu, ...$alt] as $n) {
			Name::pruefen($fabrik->praefix() . $n);
		}
	}

	/**
	 * @param list<string> $neu
	 * @param list<string> $alt
	 */
	public static function fuer(VerbindungFabrik $fabrik, string $lauf, array $neu, array $alt): self {
		return match ($fabrik->art()) {
			Verbindung::MYSQL => new EinspielortMysql($fabrik, $lauf, $neu, $alt),
			Verbindung::PGSQL => new EinspielortPgsql($fabrik, $lauf, $neu, $alt),
			Verbindung::SQLITE => new EinspielortSqlite($fabrik, $lauf, $neu, $alt),
		};
	}

	/** Verbindung, über die in die neuen Tabellen geschrieben wird; legt den Ort an, wenn es ihn noch nicht gibt */
	abstract public function oeffnen(): Verbindung;

	/** Maskierter Name der neuen Tabelle */
	abstract public function ort(Verbindung $db, string $tabelle): string;

	/** Name, unter dem SQLite den Zähler führt */
	public function name(string $tabelle): string {
		return $this->fabrik->praefix() . $tabelle;
	}

	/** Letzte Schritte vor dem Umschalten: alles auf die Platte */
	public function abschliessen(Verbindung $db): void {
		$db->schliessen();
	}

	/**
	 * Neue Tabellen an ihren Platz, alte als Sicherheitskopie zur Seite
	 *
	 * @param array<string, list<Fremdschluessel>> $fremdNeu je Tabelle, soweit sie erst nach dem Umschalten angelegt werden
	 */
	abstract public function umschalten(array $fremdNeu): void;

	/**
	 * Sicherheitskopie wieder an ihren Platz, neue Tabellen weg. Vor dem Umschalten: nur die neuen Tabellen weg.
	 *
	 * @param array<string, list<Fremdschluessel>> $fremdAlt Fremdschlüssel der alten Tabellen
	 */
	abstract public function zurueck(array $fremdAlt): void;

	/** Sicherheitskopie nach einer gelungenen Rückholung endgültig löschen */
	abstract public function kopieLoeschen(): void;

	/** Fremdschlüssel erst nach dem Umschalten anlegen (MySQL: Namen gelten für die ganze Datenbank)? */
	public function fremdschluesselDanach(): bool {
		return false;
	}
}
