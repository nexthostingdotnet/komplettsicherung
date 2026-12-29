<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Nimmt Klartext-Blöcke an (Plan 2: Block). Gleicher Inhalt wird nur einmal abgelegt. */
interface BlockSenke {
	/** Größter erlaubter Klartext je Block in Bytes */
	public const HOECHSTENS = 4194304;

	/**
	 * @param 'd'|'b'|'t'|'s'|'k' $art Daten, Verzeichnis, Tabellendaten, Schema, Konfiguration
	 * @return string Block-ID, 64 Hex-Zeichen. Der Block ist erst nach dem nächsten Festschreiben sicher am Ziel.
	 */
	public function ablegen(string $art, string $klartext): string;
}
