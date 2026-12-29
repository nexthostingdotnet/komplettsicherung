<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Ausgabe des Befehls „ls“ von smbclient lesen.
 *
 * @psalm-import-type Eintrag from Baumziel
 */
final class SmbListe {
	/** @return list<Eintrag> Namen mit Leerzeichen fehlen, die gehören nie uns */
	public static function lesen(string $text): array {
		$aus = [];
		foreach (preg_split('/\r?\n/', $text) ?: [] as $zeile) {
			if (preg_match('/^  (\S+)\s+(?:([A-Za-z]+)\s+)?(\d+)  \w{3} (\w{3} [ \d]\d \d\d:\d\d:\d\d \d{4})$/', $zeile, $t) !== 1 || $t[1] === '.' || $t[1] === '..') {
				continue;
			}
			$zeit = \DateTimeImmutable::createFromFormat('!M j H:i:s Y', (string)preg_replace('/\s+/', ' ', $t[4]), new \DateTimeZone('UTC'));
			$aus[] = [
				'name' => $t[1],
				'ordner' => str_contains($t[2], 'D'),
				'groesse' => (int)$t[3],
				'zeit' => $zeit === false ? null : $zeit->getTimestamp(),
			];
		}
		return $aus;
	}

	/**
	 * Am Ende jeder vollständigen Liste steht der Platz der Freigabe.
	 *
	 * @return array{frei: int, gesamt: int}|null null: Die Liste ist abgebrochen
	 */
	public static function platz(string $text): ?array {
		if (preg_match('/^\s+(\d+) blocks of size (\d+)\. (\d+) blocks available\s*\z/m', $text, $t) !== 1) {
			return null;
		}
		return ['frei' => (int)$t[3] * (int)$t[2], 'gesamt' => (int)$t[1] * (int)$t[2]];
	}
}
