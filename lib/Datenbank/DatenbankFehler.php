<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Fehler beim Sichern oder Einspielen der Datenbank. getMessage() ist einer der Codes, stelle() nennt höchstens Tabelle,
 * Spalte und Fehlernummer der Datenbank. Meldungen der Datenbank selbst werden nie weitergereicht: Sie enthalten Werte.
 */
class DatenbankFehler extends \RuntimeException {
	/** Datenbankart, Objektspeicher oder Aufteilung wird nicht unterstützt */
	public const ART = 'datenbank_nicht_unterstuetzt';
	public const OBJEKTSPEICHER = 'objektspeicher_nicht_unterstuetzt';
	/** Die Datenbank hat einen Befehl abgelehnt */
	public const ABFRAGE = 'datenbank_fehler';
	/** Tabellen wurden während der Sicherung mehrfach umgebaut */
	public const SCHEMA_WECHSELT = 'schema_wechselt';
	public const ZEILENZAHL = 'zeilenzahl_abweichend';
	public const PRUEFSUMME = 'pruefsumme_abweichend';
	/** Der Inhalt der Sicherung passt nicht zum Format */
	public const INHALT = 'sicherung_unlesbar';
	public const NAME = 'name_unzulaessig';
	/** Eine Spalte lässt sich auf dieser Datenbankart nicht anlegen */
	public const TYP = 'spaltentyp_nicht_uebertragbar';
	public const ZEILE_ZU_GROSS = 'zeile_zu_gross';
	/** Der Datenbanknutzer darf etwas Nötiges nicht (Tabellen oder Schema anlegen) */
	public const RECHTE = 'datenbank_rechte_fehlen';
	/** Jemand anderes hält die Datenbank fest */
	public const BENUTZT = 'datenbank_in_benutzung';

	/** @param self::* $code */
	public function __construct(
		string $code,
		private string $stelle = '',
	) {
		parent::__construct($code);
	}

	/** Lohnt ein weiterer Versuch der Sicherung nach einer Pause? */
	public function voruebergehend(): bool {
		return in_array($this->getMessage(), [self::ABFRAGE, self::SCHEMA_WECHSELT, self::BENUTZT], true);
	}

	public function stelle(): string {
		return $this->stelle;
	}
}
