<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Verzeichnislisten von FTP-Servern: MLSD (genormt) sowie LIST im Unix- und im Windows-Format.
 * Verknüpfungen und Sonderdateien werden ausgelassen.
 *
 * @psalm-import-type Eintrag from Baumziel
 */
final class FtpListe {
	/** @return Eintrag|null */
	public static function mlsd(string $zeile): ?array {
		$teile = explode(' ', $zeile, 2);
		if (count($teile) !== 2) {
			return null;
		}
		$angaben = [];
		foreach (explode(';', strtolower($teile[0])) as $angabe) {
			$paar = explode('=', $angabe, 2);
			if (count($paar) === 2) {
				$angaben[$paar[0]] = $paar[1];
			}
		}
		$art = $angaben['type'] ?? '';
		if ($art !== 'file' && $art !== 'dir') {
			return null;
		}
		$zeit = \DateTimeImmutable::createFromFormat('!YmdHis', substr($angaben['modify'] ?? '', 0, 14), new \DateTimeZone('UTC'));
		return [
			'name' => $teile[1],
			'ordner' => $art === 'dir',
			'groesse' => (int)($angaben['size'] ?? '0'),
			'zeit' => $zeit === false ? null : $zeit->getTimestamp(),
		];
	}

	/**
	 * Die Zeit bleibt offen: LIST nennt weder Zeitzone noch immer das Jahr.
	 *
	 * @return Eintrag|null
	 */
	public static function list(string $zeile): ?array {
		if (preg_match('/^([-dlbcps])\S{9,}\s+\d+\s.*?(\d+)\s+(?:\p{L}{3,4}\.?\s+\d{1,2}|\d{1,2}\.?\s+\p{L}{3,4}\.?|\d{4}-\d\d-\d\d)\s+(?:\d{1,2}:\d\d|\d{4})\s(.+)$/u', $zeile, $t) === 1) {
			return $t[1] === '-' || $t[1] === 'd'
				? ['name' => $t[3], 'ordner' => $t[1] === 'd', 'groesse' => (int)$t[2], 'zeit' => null]
				: null;
		}
		if (preg_match('/^\d\d-\d\d-\d\d(?:\d\d)?\s+\d\d:\d\d(?:[AP]M)?\s+(<DIR>|[\d.,]+)\s+(.+)$/i', $zeile, $t) === 1) {
			$ordner = strtoupper($t[1]) === '<DIR>';
			return ['name' => $t[2], 'ordner' => $ordner, 'groesse' => $ordner ? 0 : (int)str_replace(['.', ','], '', $t[1]), 'zeit' => null];
		}
		return null;
	}
}
