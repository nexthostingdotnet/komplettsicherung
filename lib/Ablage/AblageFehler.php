<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Fehler im Inhalt der Ablage (nicht der Verbindung). getMessage() ist einer der Codes. */
class AblageFehler extends \RuntimeException {
	public const BLOCK_FEHLT = 'block_fehlt';
	public const BESCHAEDIGT = 'beschaedigt';
	public const SCHLUESSEL = 'schluessel_falsch';
	public const FORMAT = 'format_unbekannt';
	public const BELEGT = 'ablage_belegt';
	/** Ein anderer Server führt diese Ablage: Hier darf nur gelesen werden */
	public const ANDERER_SERVER = 'anderer_server';

	/** Die Ablage führt inzwischen ein anderer Server als der, dessen Ablösung der Admin zugestimmt hat */
	public const BESITZER_GEAENDERT = 'besitzer_geaendert';

	/** @param self::* $code */
	public function __construct(
		string $code,
		private string $stelle = '',
		?\Throwable $vorher = null,
	) {
		parent::__construct($code, 0, $vorher);
	}

	/** Welche Datei am Ziel betroffen ist (nur IDs, keine Dateinamen des Kunden) */
	public function stelle(): string {
		return $this->stelle;
	}
}
