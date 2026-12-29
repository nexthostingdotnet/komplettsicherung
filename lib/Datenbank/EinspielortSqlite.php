<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Lauf\Stoppuhr;

/**
 * SQLite: eine neue Datei neben der alten, dann unteilbar umbenennen. Tabellen ohne Präfix dieser Nextcloud kommen aus
 * der alten Datei mit.
 */
final class EinspielortSqlite extends Einspielort {
	/** Sekunden, die auf andere Zugriffe gewartet wird */
	private const WARTEN = 30;

	private function neueDatei(): string {
		return $this->fabrik->datei() . '.ksneu-' . $this->lauf;
	}

	private function kopie(): string {
		return $this->fabrik->datei() . '.ksvorher-' . $this->lauf;
	}

	#[\Override]
	public function oeffnen(): Verbindung {
		$neu = $this->neueDatei();
		$fertig = $neu . '.angelegt';
		if (!is_file($fertig)) {
			$this->weg($neu);
			$alt = $this->fabrik->neu();
			$alt->ausfuehren('VACUUM INTO ?', [$neu], 'kopie');
			$alt->schliessen();
			$rechte = @fileperms($this->fabrik->datei());
			@chmod($neu, $rechte === false ? 0640 : $rechte & 0777);
			$db = Verbindung::sqliteDatei($neu, $this->fabrik->praefix());
			$db->ausfuehren('PRAGMA foreign_keys = OFF');
			foreach (SchemaLeser::fuer($db)->lesen() as $t) {
				$db->ausfuehren('DROP TABLE ' . $db->maskiert($this->fabrik->praefix() . $t->name), [], $t->name);
			}
			// Ansichten auf fehlende Tabellen lassen in SQLite später jedes Umbenennen scheitern
			foreach ($db->zeilen("SELECT name FROM sqlite_master WHERE type = 'view'") as $z) {
				$db->ausfuehren('DROP VIEW ' . $db->maskiert(Feld::text($z, 'name')));
			}
			$db->schliessen();
			touch($fertig);
		}
		$db = Verbindung::sqliteDatei($neu, $this->fabrik->praefix());
		$db->ausfuehren('PRAGMA foreign_keys = OFF');
		// WAL wartet nur selten auf die Platte und bleibt nach jedem Abbruch heil
		$db->wert('PRAGMA journal_mode = WAL');
		$db->ausfuehren('PRAGMA synchronous = NORMAL');
		return $db;
	}

	private function weg(string $datei): void {
		foreach (['.angelegt', '.teil', '-wal', '-shm', '-journal', ''] as $endung) {
			if (is_file($datei . $endung)) {
				unlink($datei . $endung);
			}
		}
	}

	#[\Override]
	public function ort(Verbindung $db, string $tabelle): string {
		return $db->maskiert($this->fabrik->praefix() . $tabelle);
	}

	#[\Override]
	public function abschliessen(Verbindung $db): void {
		$db->ausfuehren('PRAGMA synchronous = FULL');
		self::ohneWal($db);
		if ($db->wert('PRAGMA quick_check(1)') !== 'ok') {
			throw new DatenbankFehler(DatenbankFehler::PRUEFSUMME, 'quick_check');
		}
		$db->schliessen();
	}

	/** Alles aus der WAL-Datei in die Datenbank schreiben und sie auflösen; braucht die Datenbank für sich allein */
	private static function ohneWal(Verbindung $db): void {
		$seit = new Stoppuhr();
		$db->ausfuehren('PRAGMA busy_timeout = 1000');
		do {
			try {
				$db->zeilen('PRAGMA wal_checkpoint(TRUNCATE)');
				if (strtolower($db->wert('PRAGMA journal_mode = DELETE') ?? '') === 'delete') {
					return;
				}
			} catch (DatenbankFehler) {
				// jemand liest noch
			}
			usleep(200000);
		} while ($seit->vergangen() < self::WARTEN);
		throw new DatenbankFehler(DatenbankFehler::BENUTZT, 'sqlite');
	}

	#[\Override]
	public function umschalten(array $fremdNeu): void {
		if (is_file($this->neueDatei())) {
			$this->tauschen($this->neueDatei(), $this->kopie());
		}
		// Auch nach einem Abbruch gleich nach dem Umbenennen
		if (is_file($this->neueDatei() . '.angelegt')) {
			@unlink($this->neueDatei() . '.angelegt');
		}
	}

	#[\Override]
	public function zurueck(array $fremdAlt): void {
		if (is_file($this->kopie())) {
			$this->tauschen($this->kopie(), $this->neueDatei() . '.verworfen');
			$this->doppelt();
		}
		// Hier liegt die vorige Datenbank wieder an ihrem Platz, auch wenn erst ein früherer Aufruf sie dorthin gebracht hat
		$this->weg($this->neueDatei() . '.verworfen');
		$this->weg($this->neueDatei());
	}

	/**
	 * War das Umschalten vor dem Umbenennen abgebrochen, sind Kopie und Datenbank zwei Namen derselben Datei. Dann benennt rename() nichts
	 * um, und der zweite Name bliebe liegen. Nur diesen Namen entfernen; ist es eine andere Datei, bleibt sie.
	 */
	private function doppelt(): void {
		clearstatcache();
		$haupt = is_file($this->fabrik->datei()) ? stat($this->fabrik->datei()) : false;
		$kopie = is_file($this->kopie()) ? stat($this->kopie()) : false;
		if ($haupt !== false && $kopie !== false && $haupt['ino'] !== 0 && [$haupt['dev'], $haupt['ino']] === [$kopie['dev'], $kopie['ino']]) {
			unlink($this->kopie());
		}
	}

	/**
	 * $neu an den Platz der Datenbank, die jetzige nach $nach. Zu keinem Zeitpunkt fehlt die Datei: erst ein zweiter Name
	 * für die alte, dann unteilbares Umbenennen.
	 */
	private function tauschen(string $neu, string $nach): void {
		$haupt = $this->fabrik->datei();
		// Reste geschlossener Verbindungen dieses Prozesses freigeben
		gc_collect_cycles();
		if (is_file($haupt)) {
			$db = Verbindung::sqliteDatei($haupt, '');
			self::ohneWal($db);
			// Bis zum Umbenennen darf niemand schreiben
			$db->ausfuehren('BEGIN EXCLUSIVE');
			// Nach einem Abbruch zwischen den beiden Schritten zeigen beide Namen auf dieselbe Datei
			if (!is_file($nach) && !@link($haupt, $nach) && !(copy($haupt, $nach . '.teil') && rename($nach . '.teil', $nach))) {
				throw new DatenbankFehler(DatenbankFehler::ABFRAGE, 'kopie');
			}
			$ok = rename($neu, $haupt);
			$db->verwerfen();
			$db->schliessen();
		} else {
			$ok = rename($neu, $haupt);
		}
		if (!$ok) {
			throw new DatenbankFehler(DatenbankFehler::ABFRAGE, 'umbenennen');
		}
	}

	#[\Override]
	public function kopieLoeschen(): void {
		$this->weg($this->kopie());
	}
}
