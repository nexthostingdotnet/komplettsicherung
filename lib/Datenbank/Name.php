<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Prüfung aller Namen, die aus einer Sicherung oder einer fremden App stammen können, bevor sie in SQL landen. */
final class Name {
	/** Keine Steuerzeichen, Anführungszeichen, Backslashes und Platzhalterzeichen; MySQL erlaubt 64 Zeichen. */
	public static function pruefen(string $name): string {
		if (preg_match('/^[^\x00-\x1f\x7f"\'`\\\\?:;*]{1,64}$/Du', $name) !== 1 || trim($name) !== $name) {
			throw new DatenbankFehler(DatenbankFehler::NAME);
		}
		return $name;
	}

	/** Eigene Hilfstabellen einer Rückholung: neue Tabellen vor dem Umschalten und die Sicherheitskopie danach */
	public static function istHilfstabelle(string $name): bool {
		return preg_match('/^ks[na]_[0-9a-f]{8}_\d+$/D', $name) === 1;
	}
}
