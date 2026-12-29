<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Gemeinsames aller Ziele mit echten Ordnern (WebDAV, SFTP, FTP, SMB, Ordner): Dateien entstehen unter einem Zwischennamen und
 * werden dann umbenannt, fehlende Ordner werden angelegt, Ordner werden einzeln gelesen.
 *
 * Die abstrakten Methoden bekommen Pfade samt eingestelltem Ordner („Präfix“), nach außen gibt es nur Namen darunter.
 *
 * @psalm-type Eintrag = array{name: string, ordner: bool, groesse: int, zeit: ?int}
 */
abstract class Baumziel implements Speicherziel, RaeumtReste {
	/** Tiefer verschachtelt ist unser Aufbau nie; Schutz vor Ordnern, die auf sich selbst zeigen */
	private const TIEFE = 8;

	/** @var array<string, true> Ordner, die es sicher gibt */
	private array $bekannt = [];

	/** @param string $wurzel eingestellter Ordner; darf mit „/“ beginnen */
	public function __construct(
		private string $wurzel,
	) {
	}

	/**
	 * Ein Ordner, ohne Unterordner. Fehlt er, kommt nichts zurück.
	 *
	 * @return iterable<Eintrag>
	 * @throws ZielFehler
	 */
	abstract protected function eintraege(string $ordner): iterable;

	/** @throws ZielFehler */
	abstract protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void;

	/**
	 * Umbenennen; eine vorhandene Datei wird ersetzt.
	 *
	 * @throws ZielFehler
	 */
	abstract protected function umbenennen(string $von, string $nach): void;

	/**
	 * Schon weg ist kein Fehler.
	 *
	 * @throws ZielFehler
	 */
	abstract protected function entfernen(string $pfad): void;

	/** @throws ZielFehler */
	abstract protected function ordnerDa(string $ordner): bool;

	/**
	 * Eine Ebene anlegen; der übergeordnete Ordner ist da.
	 *
	 * @throws ZielFehler
	 */
	abstract protected function ordnerAnlegen(string $ordner): void;

	/** Änderungszeit, falls die Auflistung keine verlässliche nennt */
	protected function zeit(string $pfad): ?int {
		return null;
	}

	#[\Override]
	final public function schreiben(string $name, #[\SensitiveParameter] string $inhalt): void {
		Zielname::pruefen($name);
		$ziel = $this->pfad($name);
		$zwischen = $this->pfad(Zielname::zwischenname($name));
		$this->ordnerSicherstellen(self::ueber($ziel));
		try {
			try {
				$this->ablegen($zwischen, $inhalt);
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::FEHLT) {
					throw $e;
				}
				// Ordner inzwischen von außen gelöscht: einmal neu anlegen
				$this->bekannt = [];
				$this->ordnerSicherstellen(self::ueber($ziel));
				$this->ablegen($zwischen, $inhalt);
			}
			$this->umbenennen($zwischen, $ziel);
		} catch (ZielFehler $e) {
			try {
				$this->entfernen($zwischen);
			} catch (ZielFehler) {
				// Der erste Fehler zählt; ein Rest wird von auflisten() nicht gezeigt und später weggeräumt
			}
			throw $e;
		}
	}

	#[\Override]
	final public function auflisten(string $ordner): \Generator {
		foreach ($this->durchgehen(Zielname::ordner($ordner)) as $name => $eintrag) {
			if (!Zielname::istRest($name)) {
				yield $name => $eintrag['groesse'];
			}
		}
	}

	#[\Override]
	final public function loeschen(string $name): void {
		Zielname::pruefen($name);
		$this->entfernen($this->pfad($name));
	}

	#[\Override]
	final public function resteLoeschen(int $aelterAlsSekunden = 86400): int {
		$zahl = 0;
		foreach ($this->durchgehen('') as $name => $eintrag) {
			if (!Zielname::istRest($name)) {
				continue;
			}
			$zeit = $eintrag['zeit'] ?? $this->zeit($this->pfad($name));
			if ($zeit !== null && $zeit < time() - $aelterAlsSekunden) {
				$this->entfernen($this->pfad($name));
				$zahl++;
			}
		}
		return $zahl;
	}

	final protected function wurzel(): string {
		return $this->wurzel;
	}

	final protected function pfad(string $name): string {
		return match ($this->wurzel) {
			'' => $name,
			'/' => '/' . $name,
			default => $name === '' ? $this->wurzel : $this->wurzel . '/' . $name,
		};
	}

	final protected function geprueft(string $name): string {
		Zielname::pruefen($name);
		return $this->pfad($name);
	}

	/** @return \Generator<string, Eintrag> nur Dateien mit Namen nach unseren Regeln, Fremdes bleibt außen vor */
	private function durchgehen(string $start): \Generator {
		$offen = [$start];
		$zahl = 0;
		while (($ordner = array_pop($offen)) !== null) {
			if (++$zahl > CurlFehler::MAX_ORDNER) {
				throw new ZielFehler(ZielFehler::SERVER, 'Too many folders');
			}
			foreach ($this->eintraege($this->pfad($ordner)) as $eintrag) {
				if (!Zielname::teilGueltig($eintrag['name'])) {
					continue;
				}
				$name = ($ordner === '' ? '' : $ordner . '/') . $eintrag['name'];
				if (!$eintrag['ordner']) {
					yield $name => $eintrag;
				} elseif (substr_count($name, '/') < self::TIEFE) {
					$offen[] = $name;
				}
			}
		}
	}

	private static function ueber(string $pfad): string {
		$ende = strrpos($pfad, '/');
		return match ($ende) {
			false => '',
			0 => '/',
			default => substr($pfad, 0, $ende),
		};
	}

	private function ordnerSicherstellen(string $ordner): void {
		if ($ordner === '' || $ordner === '/' || isset($this->bekannt[$ordner])) {
			return;
		}
		if (!$this->ordnerDa($ordner)) {
			$this->ordnerSicherstellen(self::ueber($ordner));
			try {
				$this->ordnerAnlegen($ordner);
			} catch (ZielFehler $e) {
				// gleichzeitig von einem anderen Vorgang angelegt?
				if (!$this->ordnerDa($ordner)) {
					throw $e;
				}
			}
		}
		$this->bekannt[$ordner] = true;
	}
}
