<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Ziele ohne unteilbares Schreiben können nach einem harten Abbruch angefangene Dateien („.teil“) hinterlassen. Sie stören nicht
 * (auflisten() zeigt sie nie), belegen aber Platz.
 *
 * @psalm-api
 */
interface RaeumtReste {
	/**
	 * Angefangene Dateien löschen, die älter sind als angegeben (jüngere gehören vielleicht einem laufenden Schreibvorgang).
	 *
	 * @return int Zahl der gelöschten Dateien
	 * @throws ZielFehler
	 */
	public function resteLoeschen(int $aelterAlsSekunden = 86400): int;
}
