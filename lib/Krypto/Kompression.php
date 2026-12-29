<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

/** 1 Byte Kennung (0 = roh, 1 = zlib) + Inhalt. Gepackt wird nur, wenn mindestens 5 % gespart werden. */
final class Kompression {
	private const PROBE = 16384;

	public static function packen(string $klartext, int $stufe = 1): string {
		if (self::lohnt($klartext)) {
			$z = gzcompress($klartext, $stufe);
			if ($z !== false && strlen($z) <= (int)(strlen($klartext) * 0.95)) {
				return "\x01" . $z;
			}
		}
		return "\x00" . $klartext;
	}

	/** null = nicht lesbar oder größer als erlaubt (Schutz vor aufgeblähten Daten) */
	public static function auspacken(string $daten, int $hoechstens): ?string {
		$kennung = $daten[0] ?? '';
		if ($kennung === "\x00") {
			return strlen($daten) - 1 <= $hoechstens ? substr($daten, 1) : null;
		}
		if ($kennung !== "\x01") {
			return null;
		}
		$aus = @gzuncompress(substr($daten, 1), $hoechstens);
		return $aus === false ? null : $aus;
	}

	/** Große, schon gepackte Dateien (Bilder, Videos) nicht jedes Mal ganz durch zlib schicken: erst drei Proben ansehen. */
	private static function lohnt(string $klartext): bool {
		$n = strlen($klartext);
		if ($n < 64) {
			return false;
		}
		if ($n <= 8 * self::PROBE) {
			return true;
		}
		$probe = substr($klartext, 0, self::PROBE) . substr($klartext, intdiv($n, 2), self::PROBE) . substr($klartext, -self::PROBE);
		$z = gzcompress($probe, 1);
		return $z !== false && strlen($z) < (int)(strlen($probe) * 0.97);
	}
}
