<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\BlockSenke;

/**
 * Sichert die Datenbank (Plan 3). Umgesetzt von OCA\Komplettsicherung\Datenbank\DatenbankSicherung.
 *
 * Block-IDs stehen in „ergebnis“ als 64 Hex-Zeichen. Der Kern liest „ergebnis“ sonst nicht, hält aber jeden Block fest, dessen
 * ID irgendwo darin als Text vorkommt, und prüft vor dem Schreiben des Stands, dass es ihn gibt.
 */
interface DatenbankQuelle {
	/**
	 * @param array<array-key, mixed> $stand Zwischenstand des vorigen Aufrufs, leer beim ersten
	 * @return array{fertig: bool, stand: array<array-key, mixed>, ergebnis: ?array<array-key, mixed>, genau: bool}
	 */
	public function schritt(BlockSenke $senke, array $stand, Zeitbudget $budget): array;
}
