<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

/**
 * Fehler beim Verbinden mit Nexthosting. getMessage() ist einer der Codes unten: zuerst die der Schnittstelle, danach eigene.
 * Texte für den Admin macht Fehlertexte. Nie eine Ausnahme des HTTP-Dienstes anhängen, darin stehen Anfrage und Kopfzeilen.
 *
 * @psalm-api
 */
final class NexthostingFehler extends \RuntimeException {
	public const AUSGESCHALTET = 'ausgeschaltet';
	public const ZU_OFT = 'zu_oft';
	public const RUECKADRESSE = 'rueckadresse';
	public const EINGABE = 'eingabe';
	public const KOPPLUNG_UNBEKANNT = 'kopplung_unbekannt';
	public const CODE_UNGUELTIG = 'code_ungueltig';
	public const CODE_ABGELAUFEN = 'code_abgelaufen';
	public const CODE_BENUTZT = 'code_benutzt';
	public const PRUEFWERT_FALSCH = 'pruefwert_falsch';
	public const KEIN_SPEICHER = 'kein_speicher';
	public const GESPERRT = 'gesperrt';
	public const ZU_VIELE_BEREICHE = 'zu_viele_bereiche';
	public const BEREICH_UNBEKANNT = 'bereich_unbekannt';
	public const SPEICHER_NICHT_ERREICHBAR = 'speicher_nicht_erreichbar';
	public const SPEICHER_FEHLER = 'speicher_fehler';
	public const TOKEN_UNGUELTIG = 'token_ungueltig';
	public const GETRENNT = 'getrennt';
	public const INTERN = 'intern';

	/** Keine Antwort von nexthosting.net */
	public const NICHT_ERREICHBAR = 'nicht_erreichbar';
	/** Eine andere Aktion an der Verbindung läuft gerade */
	public const LAEUFT = 'laeuft';
	/** Eine Sicherung oder Rückholung läuft oder wartet; solange bleibt das Speicherziel, wie es ist */
	public const BELEGT = 'belegt';
	/** Der nächste Versuch ist noch nicht an der Reihe */
	public const WARTEN = 'warten';
	/** Rücksprung oder Aktion ohne passende offene Kopplung */
	public const UNBEKANNT = 'unbekannt';
	public const NICHT_VERBUNDEN = 'nicht_verbunden';
	/** Es ist schon ein anderes Speicherziel eingerichtet; der Admin muss das Ersetzen bestätigen */
	public const ANDERES_ZIEL = 'anderes_ziel';
	/** Verbunden, aber der Speicher hat die Probe nicht bestanden */
	public const PRUEFUNG = 'pruefung';
	/** Diese Bestätigung braucht ein frisches Passwort */
	public const PASSWORT = 'passwort';
	/** Es wartet inzwischen etwas anderes als das, was der Admin gesehen hat */
	public const GEAENDERT = 'geaendert';
	/** Das gespeicherte Token lässt sich nicht mehr entschlüsseln */
	public const UNLESBAR = 'unlesbar';

	/** Alle Werte aus der Fehlertabelle der Schnittstelle */
	public const VOM_SERVER = [
		self::AUSGESCHALTET, self::ZU_OFT, self::RUECKADRESSE, self::EINGABE, self::KOPPLUNG_UNBEKANNT, self::CODE_UNGUELTIG,
		self::CODE_ABGELAUFEN, self::CODE_BENUTZT, self::PRUEFWERT_FALSCH, self::KEIN_SPEICHER, self::GESPERRT,
		self::ZU_VIELE_BEREICHE, self::BEREICH_UNBEKANNT, self::SPEICHER_NICHT_ERREICHBAR, self::SPEICHER_FEHLER,
		self::TOKEN_UNGUELTIG, self::GETRENNT, self::INTERN,
	];

	/**
	 * @param int|null $warten Sekunden bis zum nächsten sinnvollen Versuch
	 * @param string $technik kurzer Grund fürs Protokoll, nie Werte aus Anfrage oder Antwort
	 */
	public function __construct(
		string $code,
		private ?int $warten = null,
		private string $technik = '',
	) {
		parent::__construct($code);
	}

	public function warten(): ?int {
		return $this->warten;
	}

	public function technik(): string {
		return $this->technik;
	}
}
