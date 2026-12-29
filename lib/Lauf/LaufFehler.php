<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

/** Der Lauf kann so nicht weitergehen. getMessage() ist einer der Codes. */
class LaufFehler extends \RuntimeException {
	/** Ein anderer Prozess arbeitet gerade */
	public const BELEGT = 'belegt';
	/** Die eigene Vermietung ist abgelaufen und ein anderer Prozess hat übernommen */
	public const VERMIETUNG_VERLOREN = 'vermietung_verloren';
	public const NICHT_EINGERICHTET = 'nicht_eingerichtet';
	/** Der Notfallschlüssel wurde noch nicht bestätigt */
	public const NICHT_BESTAETIGT = 'nicht_bestaetigt';
	public const OBJEKTSPEICHER = 'objektspeicher';
	public const ORACLE = 'oracle';
	/** Datenverzeichnis fehlt oder trägt keine Kennung (z. B. Platte nicht eingehängt) */
	public const DATENVERZEICHNIS = 'datenverzeichnis';
	/** Zu wenig Platz oder keine Schreibrechte im Arbeitsordner auf diesem Server */
	public const ARBEITSORDNER = 'arbeitsordner';
	public const VERSCHLUESSELUNG = 'serverseitige_verschluesselung';
	public const ABGEBROCHEN = 'abgebrochen';
	/** Mehrmals hintereinander hart beendet, ohne voranzukommen */
	public const ABSTUERZE = 'abstuerze';
	/** Der neue Stand verweist auf Blöcke, die es nicht gibt */
	public const LUECKENHAFT = 'lueckenhaft';
	/** Das Verzeichnis der Ablage wird erst noch vom Ziel geladen, und die Zeit reichte nicht. Beim nächsten Mal geht es dort weiter */
	public const VERZEICHNIS = 'verzeichnis_laedt';
	/** Den gewählten Stand gibt es im Speicher nicht (mehr) */
	public const KEIN_STAND = 'stand_unbekannt';
	public const INTERN = 'intern';

	/** @param self::* $code */
	public function __construct(
		string $code,
		?\Throwable $vorher = null,
	) {
		parent::__construct($code, 0, $vorher);
	}
}
