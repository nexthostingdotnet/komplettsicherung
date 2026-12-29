<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCP\IConfig;

/** Wo auf diesem Server was liegt. */
class Nextcloudpfade {
	public const DATEN = 'daten';
	public const THEMES = 'themes';

	public function __construct(
		private IConfig $config,
	) {
	}

	/** @throws LaufFehler DATENVERZEICHNIS, wenn es fehlt oder keine Kennung hat (Platte nicht eingehängt) */
	public function datenverzeichnis(): string {
		$roh = $this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$pfad = realpath($roh);
		if ($pfad === false || !is_dir($pfad) || !is_readable($pfad) || (!is_file($pfad . '/.ncdata') && !is_file($pfad . '/.ocdata'))) {
			throw new LaufFehler(LaufFehler::DATENVERZEICHNIS);
		}
		return $pfad;
	}

	/** Version, zu der Datenbank und Dateien gehören */
	public function version(): string {
		return $this->config->getSystemValueString('version', '');
	}

	public function instanz(): string {
		return $this->config->getSystemValueString('instanceid', '');
	}

	/**
	 * Eigener Arbeitsordner im Datenverzeichnis, nur für den Webserver lesbar. Darin liegen angefangene Packs, also schon
	 * verschlüsselte Blöcke.
	 */
	public function arbeitsordner(): string {
		$o = $this->datenverzeichnis() . '/appdata_' . $this->instanz() . '/komplettsicherung/arbeit';
		if (!is_dir($o) && !@mkdir($o, 0700, true) && !is_dir($o)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		if (!is_writable($o)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		return $o;
	}

	/**
	 * Alles, was als Dateibaum gesichert wird.
	 *
	 * @return array<string, string> Schlüssel im Stand => absoluter Pfad
	 */
	public function wurzeln(): array {
		$aus = [self::DATEN => $this->datenverzeichnis()];
		$n = 0;
		foreach (\OC::$APPSROOTS as $a) {
			$pfad = realpath($a['path']);
			if ($a['writable'] && $pfad !== false && is_dir($pfad)) {
				$aus['apps/' . $n] = $pfad;
				$n++;
			}
		}
		$themes = realpath(\OC::$SERVERROOT . '/themes');
		if ($themes !== false && is_dir($themes)) {
			$aus[self::THEMES] = $themes;
		}
		return $aus;
	}

	/** @return list<string> alle *.php im Konfigurationsordner */
	public function konfigurationsdateien(): array {
		$ordner = rtrim(\OC::$configDir, '/');
		$aus = [];
		$namen = @scandir($ordner);
		foreach ($namen === false ? [] : $namen as $name) {
			if (str_ends_with($name, '.php') && is_file($ordner . '/' . $name)) {
				$aus[] = $ordner . '/' . $name;
			}
		}
		return $aus;
	}

	/** Relativer Pfad der SQLite-Datei im Datenverzeichnis, null bei anderen Datenbanken */
	public function sqliteDatei(): ?string {
		// Die Installation schreibt sqlite3, ältere Konfigurationen und die Vorgabe sagen sqlite. Die Datei darf nie gelesen werden:
		// Schon Öffnen und Schließen im selben Prozess hebt die Sperren von SQLite auf
		if (!in_array($this->config->getSystemValueString('dbtype', 'sqlite'), ['sqlite', 'sqlite3'], true)) {
			return null;
		}
		return $this->config->getSystemValueString('dbname', 'owncloud') . '.db';
	}

	/** @return list<string> eingestellte Logdateien (absolute Pfade) */
	public function logdateien(): array {
		$aus = [];
		foreach (['logfile', 'logfile_audit'] as $k) {
			$v = $this->config->getSystemValueString($k, '');
			if ($v !== '') {
				$aus[] = $v;
			}
		}
		return $aus;
	}
}
