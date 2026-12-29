<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

/**
 * Was absichtlich nicht gesichert wird (Plan 3). Jede Regel gilt nur an ihrer festen Stelle: Ein Ordner „uploads“ oder „cache“ in den
 * Dateien eines Nutzers wird gesichert, nur <nutzer>/uploads daneben nicht. Der Stand nennt je Regel, wie oft sie griff, mit
 * Beispielen.
 */
final class Ausschluss {
	/** Ordner in appdata_*, die Nextcloud selbst wieder füllt */
	private const APPDATA_CACHE = ['js', 'css', 'dav-photocache', 'appstore'];

	/**
	 * @param string $daten Datenverzeichnis
	 * @param string $instanz instanceid, für den eigenen Arbeitsordner
	 * @param string|null $sqlite Name der SQLite-Datei; ihr Inhalt kommt aus der Datenbank-Sicherung
	 * @param list<string> $logs absolute Pfade der Logdateien
	 */
	public function __construct(
		private string $daten,
		private string $instanz,
		private ?string $sqlite,
		private array $logs,
	) {
	}

	/**
	 * @param string $wurzel Schlüssel der Wurzel
	 * @param string $pfad relativ zur Wurzel, ohne führenden Schrägstrich
	 * @return string|null Name der Regel, null = wird gesichert
	 */
	public function regel(string $wurzel, string $pfad, bool $ordner): ?string {
		$t = explode('/', $pfad);
		$tiefe = count($t);
		if ($tiefe === 1 && Eigennamen::fundbuero($t[0], $ordner)) {
			return 'fundbuero';
		}
		if ($wurzel !== Nextcloudpfade::DATEN) {
			// Arbeitskopien der Rückholung neben den Apps und Themes
			return $ordner && $tiefe === 1 && Eigennamen::versteckteKopie($t[0], true) ? 'vorher' : null;
		}
		if ($ordner) {
			if ($tiefe === 1) {
				return match (true) {
					Eigennamen::updater($t[0], true, $this->instanz) => 'updater',
					Eigennamen::kopie($t[0], true) => 'vorher',
					default => null,
				};
			}
			if ($tiefe !== 2) {
				return null;
			}
			if (str_starts_with($t[0], 'appdata_')) {
				return match (true) {
					$t[1] === 'preview' => 'vorschau',
					in_array($t[1], self::APPDATA_CACHE, true) => 'zwischenspeicher',
					$t[0] === 'appdata_' . $this->instanz && $t[1] === 'komplettsicherung' => 'arbeitsordner',
					default => null,
				};
			}
			return match ($t[1]) {
				'uploads' => 'uploads',
				'cache' => 'zwischenspeicher',
				default => null,
			};
		}
		if ($tiefe === 1) {
			if (Eigennamen::log($t[0], false)) {
				return 'log';
			}
			if (Eigennamen::sqlite($t[0], false, $this->sqlite ?? '')) {
				return 'datenbankdatei';
			}
		}
		if (str_ends_with($pfad, '.part')) {
			return 'teiluebertragung';
		}
		return in_array($this->daten . '/' . $pfad, $this->logs, true) ? 'log' : null;
	}
}
