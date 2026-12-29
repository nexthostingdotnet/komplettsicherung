<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Quelle\Eigennamen;

/**
 * Protokoll der Rückholung auf der Platte. Es liegt im Datenverzeichnis und nicht in der Datenbank, weil genau die ersetzt
 * wird. Jede Änderung wird vollständig neben die alte Datei geschrieben und dann umbenannt.
 *
 * Eine Dateisperre verhindert, dass zwei Prozesse gleichzeitig arbeiten; sie endet mit dem Prozess von selbst. „e“ beim Öffnen: Ein
 * Kindprozess erbt sie nicht, sonst hielte er sie weiter.
 */
final class Protokoll {
	public const ORDNER = Eigennamen::PROTOKOLL;
	private const DATEI = 'protokoll.json';
	public const FORMAT = 1;

	/** @var array<string, mixed> */
	private array $daten = [];
	/** @var resource|null */
	private $sperre = null;

	public function __construct(
		private string $datenordner,
	) {
	}

	public function ordner(): string {
		return $this->datenordner . '/' . self::ORDNER;
	}

	/** @throws GanzFehler LAEUFT, wenn ein anderer Prozess arbeitet */
	public function sperren(): void {
		$o = $this->ordner();
		if (!is_dir($o) && !@mkdir($o, 0700) && !is_dir($o)) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		if (is_link($o)) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		$f = @fopen($o . '/sperre', 'ce');
		if ($f === false) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		if (!flock($f, LOCK_EX | LOCK_NB)) {
			throw new GanzFehler(GanzFehler::LAEUFT);
		}
		$this->sperre = $f;
		$this->laden();
	}

	public function freigeben(): void {
		if ($this->sperre !== null) {
			$f = $this->sperre;
			$this->sperre = null;
			flock($f, LOCK_UN);
			fclose($f);
		}

	}

	/** Arbeitet gerade ein Prozess? */
	public function inArbeit(): bool {
		$datei = $this->ordner() . '/sperre';
		// Erst fragen: Mit „debug“ schreibt Nextcloud auch unterdrückte Warnungen ins Log, und die Oberfläche fragt alle paar Sekunden
		$f = is_file($datei) ? @fopen($datei, 'r') : false;
		if ($f === false) {
			return false;
		}
		$frei = flock($f, LOCK_SH | LOCK_NB);
		fclose($f);
		return !$frei;
	}

	public function laden(): void {
		$datei = $this->ordner() . '/' . self::DATEI;
		$text = is_file($datei) ? @file_get_contents($datei) : false;
		/** @var mixed $d */
		$d = $text === false ? [] : json_decode($text, true);
		if (!is_array($d)) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		// Ein anderer Aufbau, etwa von einer neueren Version der App: lieber nichts tun als etwas Falsches
		if (($d['format'] ?? self::FORMAT) !== self::FORMAT) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		/** @var array<string, mixed> $d */
		$this->daten = $d;
	}

	/** @param array<string, mixed> $daten ersetzt alles bisherige */
	public function anfangen(array $daten): void {
		$this->daten = $daten;
		$this->schreiben();
	}

	/** @return array<string, mixed> */
	public function alles(): array {
		return $this->daten;
	}

	/** @param array<string, mixed> $werte */
	public function merken(array $werte): void {
		$this->daten = array_merge($this->daten, $werte);
		$this->schreiben();
	}

	public function text(string $k): string {
		/** @var mixed $w */
		$w = $this->daten[$k] ?? '';
		return is_string($w) ? $w : '';
	}

	/** @return array<array-key, mixed> */
	public function feld(string $k): array {
		/** @var mixed $w */
		$w = $this->daten[$k] ?? [];
		return is_array($w) ? $w : [];
	}

	/** @return list<string> */
	public function texte(string $k): array {
		$aus = [];
		/** @var mixed $w */
		foreach ($this->feld($k) as $w) {
			if (is_string($w)) {
				$aus[] = $w;
			}
		}
		return $aus;
	}

	private function schreiben(): void {
		self::datei($this->ordner() . '/' . self::DATEI, json_encode($this->daten, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
	}

	/** Datei im Protokollordner ablegen: ganz oder gar nicht, nur für den Webserver lesbar */
	public function ablegen(string $name, string $inhalt): void {
		self::datei($this->ordner() . '/' . $name, $inhalt);
	}

	public function lesen(string $name): ?string {
		$t = @file_get_contents($this->ordner() . '/' . $name);
		return $t === false ? null : $t;
	}

	public function anhaengen(string $name, string $zeile): void {
		@file_put_contents($this->ordner() . '/' . $name, $zeile . "\n", FILE_APPEND);
		@chmod($this->ordner() . '/' . $name, 0600);
	}

	public function entfernen(string $name): void {
		Ordnertausch::entfernen($this->ordner() . '/' . $name);
	}

	private static function datei(string $pfad, string $inhalt): void {
		$neu = $pfad . '.neu';
		$f = @fopen($neu, 'w');
		if ($f === false) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
		@chmod($neu, 0600);
		$ok = fwrite($f, $inhalt) === strlen($inhalt) && fflush($f) && fsync($f);
		fclose($f);
		if (!$ok || !rename($neu, $pfad)) {
			throw new GanzFehler(GanzFehler::PROTOKOLL);
		}
	}
}
