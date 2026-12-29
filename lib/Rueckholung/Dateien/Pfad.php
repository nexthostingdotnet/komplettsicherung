<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Dateien;

/** Prüft Pfade aus der Oberfläche, von occ und aus dem Stand, bevor sie irgendwo benutzt werden. */
final class Pfad {
	private const TIEFE = 512;

	/**
	 * Relativer Pfad in Teile zerlegt. Leerer Pfad = Wurzel.
	 *
	 * @return list<string>
	 * @throws \InvalidArgumentException
	 */
	public static function teile(string $pfad): array {
		if ($pfad === '') {
			return [];
		}
		$teile = explode('/', $pfad);
		if (count($teile) > self::TIEFE) {
			throw new \InvalidArgumentException('pfad');
		}
		foreach ($teile as $t) {
			if (!self::nameErlaubt($t)) {
				throw new \InvalidArgumentException('pfad');
			}
		}
		return $teile;
	}

	/** Ein einzelner Name: nicht leer, kein „.“ oder „..“, kein Trenner (auch kein Backslash) und keine Steuerzeichen */
	public static function nameErlaubt(string $name): bool {
		return $name !== '' && $name !== '.' && $name !== '..' && strlen($name) <= 1000 && strpbrk($name, "/\\\0") === false
			&& preg_match('/[\x00-\x1f\x7f]/', $name) !== 1;
	}
}
