<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\Feld;

/**
 * Holt einen Verzeichnisbaum aus der Sicherung in einen eigenen, neuen Ordner. Verweise (Symlinks) legt es nie an. Ein
 * Eintrag mit beschädigten Blöcken wird ausgelassen und genannt, der Rest kommt trotzdem zurück.
 *
 * Wiederholbar: Dateien, die mit richtiger Größe und Zeit schon daliegen, bleiben. Die Zeit wird erst gesetzt, wenn die
 * Datei vollständig ist.
 */
final class DateiHolung {
	public const BESCHAEDIGT = 'beschaedigt';

	private const TIEFE = 400;

	private int $dateien = 0;
	private int $bytes = 0;

	/**
	 * @param \Closure(string, string, \Exception|null=): void $luecke Pfad, Grund (beschaedigt|verweis, vom Aufrufer auch ausgelassen) und woran es lag. Darf werfen, dann ist Schluss
	 * @param \Closure(int, int): void $takt Dateien und Bytes bisher
	 */
	public function __construct(
		private BlockQuelle $bloecke,
		private StandQuelle $quelle,
		private \Closure $luecke,
		private \Closure $takt,
	) {
	}

	/**
	 * @param \Closure(string, bool): bool $nehmen entscheidet über Einträge der obersten Ebene (Name, ist Ordner)
	 * @throws GanzFehler
	 */
	public function holen(string $baumId, string $ziel, string $anzeige, \Closure $nehmen): void {
		if (!is_dir($ziel) && !@mkdir($ziel, 0700)) {
			throw new GanzFehler(GanzFehler::DATEI);
		}
		$this->ordner($baumId, $ziel, $anzeige, $nehmen, 0);
	}

	/** @param (\Closure(string, bool): bool)|null $nehmen */
	private function ordner(string $baumId, string $ziel, string $anzeige, ?\Closure $nehmen, int $tiefe): void {
		if ($tiefe > self::TIEFE) {
			throw new GanzFehler(GanzFehler::NAME);
		}
		try {
			foreach ($this->quelle->eintraege($baumId) as $e) {
				$name = Feld::text($e, 'name');
				if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255 || strpbrk($name, "/\0") !== false) {
					throw new GanzFehler(GanzFehler::NAME);
				}
				$art = Feld::text($e, 'art');
				if ($nehmen !== null && !$nehmen($name, $art === 'ordner')) {
					continue;
				}
				$pfad = $ziel . '/' . $name;
				$zeig = $anzeige . '/' . $name;
				if ($art === 'ordner') {
					if (is_link($pfad) || !is_dir($pfad) && !@mkdir($pfad, 0700)) {
						throw new GanzFehler(GanzFehler::DATEI);
					}
					$this->ordner(Feld::bloecke(['baum' => [$e['baum'] ?? null]], 'baum')[0], $pfad, $zeig, null, $tiefe + 1);
					@chmod($pfad, (Feld::zahl($e, 'rechte') & 0777) | 0700);
					@touch($pfad, max(0, Feld::zahl($e, 'mtime')));
				} elseif ($art === 'datei') {
					$this->datei($e, $pfad, $zeig);
				} else {
					($this->luecke)($zeig, 'verweis');
				}
			}
		} catch (AblageFehler|DatenbankFehler $f) {
			($this->luecke)($anzeige, self::BESCHAEDIGT, $f);
		}
	}

	/** @param array<string, mixed> $e */
	private function datei(array $e, string $pfad, string $anzeige): void {
		$groesse = Feld::zahl($e, 'groesse');
		$zeit = max(0, Feld::zahl($e, 'mtime'));
		$s = Ordnertausch::gibt($pfad) ? @lstat($pfad) : false;
		if ($s !== false) {
			if (($s['mode'] & 0170000) === 0100000 && $s['size'] === $groesse && $s['mtime'] === $zeit) {
				$this->gezaehlt($groesse);
				return;
			}
			if (!@unlink($pfad)) {
				throw new GanzFehler(GanzFehler::DATEI);
			}
		}
		$f = @fopen($pfad, 'x');
		if ($f === false) {
			throw new GanzFehler(GanzFehler::DATEI);
		}
		$da = 0;
		$grund = null;
		try {
			foreach (Feld::bloecke($e, 'bloecke') as $id) {
				$b = $this->bloecke->holen('d', $id);
				$da += strlen($b);
				if ($da > $groesse) {
					break;
				}
				if (@fwrite($f, $b) !== strlen($b)) {
					throw new GanzFehler(GanzFehler::PLATZ);
				}
			}
		} catch (AblageFehler|DatenbankFehler $t) {
			$da = -1;
			$grund = $t;
		} catch (\Throwable $t) {
			fclose($f);
			@unlink($pfad);
			throw $t;
		}
		if (!fclose($f)) {
			throw new GanzFehler(GanzFehler::PLATZ);
		}
		if ($da !== $groesse) {
			@unlink($pfad);
			($this->luecke)($anzeige, self::BESCHAEDIGT, $grund);
			return;
		}
		@chmod($pfad, (Feld::zahl($e, 'rechte') & 0777) | 0600);
		@touch($pfad, $zeit);
		$this->gezaehlt($groesse);
	}

	private function gezaehlt(int $bytes): void {
		$this->dateien++;
		$this->bytes += $bytes;
		($this->takt)($this->dateien, $this->bytes);
	}
}
