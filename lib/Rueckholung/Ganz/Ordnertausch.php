<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/**
 * Tauscht Einträge eines Ordners gegen vorbereitete aus und wieder zurück, nur durch Umbenennen. Welche Namen alt und welche
 * neu sind, steht vorher im Protokoll; wo sie gerade liegen, zeigt die Platte. Damit geht es nach jedem Abbruch weiter.
 *
 * @psalm-type Tausch = array{ziel: string, neu: string, vorher: string, namen_alt: list<string>, namen_neu: list<string>}
 */
final class Ordnertausch {
	/** @param Tausch $t */
	public static function hin(array $t): void {
		if ($t['namen_alt'] !== [] && !is_dir($t['vorher']) && !@mkdir($t['vorher'], 0750)) {
			throw new GanzFehler(GanzFehler::DATEI, 'vorher');
		}
		if ($t['namen_alt'] !== [] && str_starts_with(basename($t['vorher']), '.')) {
			// Liegt im Webverzeichnis: Alter Programmcode soll von außen nicht mehr aufrufbar sein
			@file_put_contents($t['vorher'] . '/.htaccess', "Require all denied\n");
		}
		// Erst alles Alte weg, dann alles Neue hin: So ist an der Platte immer zu erkennen, was schon getauscht ist
		foreach ($t['namen_alt'] as $n) {
			if (!self::gibt($t['vorher'] . '/' . $n) && self::gibt($t['ziel'] . '/' . $n)) {
				self::umbenennen($t['ziel'] . '/' . $n, $t['vorher'] . '/' . $n);
			}
		}
		foreach ($t['namen_neu'] as $n) {
			if (self::gibt($t['neu'] . '/' . $n)) {
				self::umbenennen($t['neu'] . '/' . $n, $t['ziel'] . '/' . $n);
			}
		}
	}

	/** @param Tausch $t */
	public static function zurueck(array $t): void {
		foreach ($t['namen_neu'] as $n) {
			$istNeu = !self::gibt($t['neu'] . '/' . $n) && (!in_array($n, $t['namen_alt'], true) || self::gibt($t['vorher'] . '/' . $n));
			if ($istNeu && self::gibt($t['ziel'] . '/' . $n)) {
				if (!is_dir($t['neu']) && !@mkdir($t['neu'], 0700)) {
					throw new GanzFehler(GanzFehler::DATEI, 'neu');
				}
				self::umbenennen($t['ziel'] . '/' . $n, $t['neu'] . '/' . $n);
			}
		}
		foreach ($t['namen_alt'] as $n) {
			if (self::gibt($t['vorher'] . '/' . $n)) {
				self::umbenennen($t['vorher'] . '/' . $n, $t['ziel'] . '/' . $n);
			}
		}
		self::entfernen($t['vorher'] . '/.htaccess');
		if (is_dir($t['vorher'])) {
			@rmdir($t['vorher']);
		}
	}

	private static function umbenennen(string $von, string $nach): void {
		if (self::gibt($nach) || !@rename($von, $nach)) {
			throw new GanzFehler(GanzFehler::DATEI, 'umbenennen');
		}
	}

	/** Auch ein Verweis ins Leere zählt */
	public static function gibt(string $pfad): bool {
		clearstatcache(true, $pfad);
		// Nicht lstat(): Fehlt der Pfad, was hier der Normalfall ist, warnt PHP, und mit „debug“ schreibt Nextcloud auch unterdrückte Warnungen ins Protokoll
		return is_link($pfad) || file_exists($pfad);
	}

	/** Eine Datei oder einen Verweis löschen, wenn es sie gibt */
	public static function entfernen(string $pfad): void {
		if (self::gibt($pfad)) {
			@unlink($pfad);
		}
	}

	/** Ordner samt Inhalt löschen, Verweise werden nicht verfolgt */
	public static function loeschen(string $pfad): void {
		if (is_link($pfad) || !is_dir($pfad)) {
			self::entfernen($pfad);
			return;
		}
		$d = @opendir($pfad);
		if ($d === false) {
			return;
		}
		while (($n = readdir($d)) !== false) {
			if ($n !== '.' && $n !== '..') {
				self::loeschen($pfad . '/' . $n);
			}
		}
		closedir($d);
		@rmdir($pfad);
	}
}
