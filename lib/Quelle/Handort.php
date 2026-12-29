<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

/**
 * Stellt fest, ob eine geöffnete Datei oder ein geöffnetes Verzeichnis wirklich unter dem erwarteten Pfad liegt. Wer in seinen Ordner
 * schreiben darf (SSH, externe Programme), könnte ihn zwischen Nachsehen und Öffnen gegen einen Verweis tauschen; gesichert würde dann
 * eine fremde Datei. PHP kennt kein O_NOFOLLOW, aber Linux nennt unter /proc/self/fd den echten Pfad jeder offenen Datei.
 */
final class Handort {
	private const FD = '/proc/self/fd';
	/** Nummer der zuletzt gefundenen Datei; beim Lesen vieler kleiner Dateien fast immer dieselbe */
	private static int $zuletzt = 3;

	/**
	 * @param string $pfad echter Pfad ohne Verweise
	 * @param array{dev: int, ino: int, ...}|null $stat fstat() der offenen Datei; null bei einem Verzeichnis, dafür gibt es in PHP keines
	 */
	public static function stimmt(string $pfad, ?array $stat): bool {
		$z = self::ziel((string)self::$zuletzt);
		if ($z !== false && self::passt($z, self::$zuletzt, $pfad, $stat)) {
			return true;
		}
		$lesbar = false;
		$alle = @scandir(self::FD);
		foreach ($alle === false ? [] : $alle as $n) {
			$z = ctype_digit($n) ? self::ziel($n) : false;
			if ($z === false) {
				continue;
			}
			$lesbar = $lesbar || str_starts_with($z, '/');
			if (self::passt($z, (int)$n, $pfad, $stat)) {
				self::$zuletzt = (int)$n;
				return true;
			}
		}
		return !$lesbar && self::ueberPfad($pfad, $stat);
	}

	/** Auch scandir() selbst hatte eben noch eine Nummer, die es jetzt nicht mehr gibt */
	private static function ziel(string $nr): string|false {
		return is_link(self::FD . '/' . $nr) ? @readlink(self::FD . '/' . $nr) : false;
	}

	/** @param array{dev: int, ino: int, ...}|null $stat */
	private static function passt(string $ist, int $nr, string $pfad, ?array $stat): bool {
		// „(deleted)“: lag dort und ist inzwischen ersetzt oder gelöscht, das ist beim Speichern der Normalfall
		if ($ist !== $pfad && $ist !== $pfad . ' (deleted)') {
			return false;
		}
		if ($stat === null) {
			return true;
		}
		clearstatcache();
		$s = @stat(self::FD . '/' . $nr);
		return $s !== false && $s['dev'] === $stat['dev'] && $s['ino'] === $stat['ino'];
	}

	/**
	 * Ohne /proc (open_basedir, andere Systeme): der Pfad enthält keinen Verweis, und dort liegt genau diese Datei.
	 *
	 * @param array{dev: int, ino: int, ...}|null $stat
	 */
	private static function ueberPfad(string $pfad, ?array $stat): bool {
		clearstatcache(true);
		if (realpath($pfad) !== $pfad) {
			return false;
		}
		$s = @lstat($pfad);
		if ($s === false || $stat !== null && ($s['dev'] !== $stat['dev'] || $s['ino'] !== $stat['ino'])) {
			return false;
		}
		clearstatcache(true);
		return realpath($pfad) === $pfad;
	}
}
