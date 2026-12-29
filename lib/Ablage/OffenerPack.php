<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Lauf\LaufFehler;

/**
 * Ein angefangener Pack im Arbeitsordner: „offen-<nr>.pack“ mit den fertig verschlüsselten Blöcken und „offen-<nr>.verz“ mit
 * einer Zeile je Block. sichern() schreibt beide sicher auf die Platte und nennt die Längen; nach einem Abbruch wird genau
 * dorthin zurückgeschnitten.
 */
final class OffenerPack {
	/** @var array<string, string> Block-ID => „Art Beginn Länge“ */
	private array $bloecke = [];
	private int $laenge = 0;
	private int $verzLaenge = 0;
	private bool $zu = false;

	/**
	 * @param resource $daten
	 * @param resource $verz
	 */
	private function __construct(
		private string $ordner,
		public readonly string $klasse,
		public readonly string $nr,
		private $daten,
		private $verz,
	) {
	}

	public static function neu(string $ordner, string $klasse): self {
		$nr = bin2hex(random_bytes(16));
		return new self($ordner, $klasse, $nr, self::auf(self::pfad($ordner, $nr, 'pack'), 'x+b'), self::auf(self::pfad($ordner, $nr, 'verz'), 'x+b'));
	}

	/** Angefangenen Pack auf den gemerkten Stand zurücksetzen; null = die Dateien sind weg oder zu kurz. */
	public static function fortsetzen(string $ordner, string $klasse, string $nr, int $laenge, int $verzLaenge): ?self {
		if (preg_match('/\A[0-9a-f]{32}\z/', $nr) !== 1) {
			return null;
		}
		$pack = self::pfad($ordner, $nr, 'pack');
		$verz = self::pfad($ordner, $nr, 'verz');
		if (!is_file($pack) || !is_file($verz) || filesize($pack) < $laenge || filesize($verz) < $verzLaenge) {
			return null;
		}
		$p = new self($ordner, $klasse, $nr, self::auf($pack, 'r+b'), self::auf($verz, 'r+b'));
		if (!ftruncate($p->daten, max(0, $laenge)) || !ftruncate($p->verz, max(0, $verzLaenge))) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		while (($zeile = fgets($p->verz)) !== false) {
			$t = explode(' ', rtrim($zeile, "\n"), 2);
			if (count($t) !== 2 || !Namen::istId($t[0])) {
				return null;
			}
			$p->bloecke[$t[0]] = $t[1];
		}
		fseek($p->daten, 0, SEEK_END);
		fseek($p->verz, 0, SEEK_END);
		$p->laenge = $laenge;
		$p->verzLaenge = $verzLaenge;
		return $p;
	}

	public function enthaelt(string $id): bool {
		return isset($this->bloecke[$id]);
	}

	public function anhaengen(string $art, string $id, string $verschluesselt): void {
		$zeile = $id . ' ' . $art . ' ' . $this->laenge . ' ' . strlen($verschluesselt) . "\n";
		if (@fwrite($this->daten, $verschluesselt) !== strlen($verschluesselt) || @fwrite($this->verz, $zeile) !== strlen($zeile)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		$this->bloecke[$id] = $art . ' ' . $this->laenge . ' ' . strlen($verschluesselt);
		$this->laenge += strlen($verschluesselt);
		$this->verzLaenge += strlen($zeile);
	}

	public function voll(int $ziel): bool {
		return $this->laenge >= $ziel || count($this->bloecke) >= PackDatei::BLOECKE;
	}

	public function leer(): bool {
		return $this->bloecke === [];
	}

	/** @return array{klasse: string, nr: string, laenge: int, verz: int} */
	public function sichern(): array {
		if (!fflush($this->daten) || !fflush($this->verz) || !fsync($this->daten) || !fsync($this->verz)) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		return ['klasse' => $this->klasse, 'nr' => $this->nr, 'laenge' => $this->laenge, 'verz' => $this->verzLaenge];
	}

	/** @return list<array{0: string, 1: string, 2: int, 3: int}> */
	public function bloecke(): array {
		$aus = [];
		foreach ($this->bloecke as $id => $b) {
			$t = explode(' ', $b);
			$aus[] = [$t[0], $id, (int)($t[1] ?? 0), (int)($t[2] ?? 0)];
		}
		return $aus;
	}

	public function inhalt(): string {
		fflush($this->daten);
		$d = stream_get_contents($this->daten, $this->laenge, 0);
		if ($d === false || strlen($d) !== $this->laenge) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		return $d;
	}

	public function schliessen(): void {
		if ($this->zu) {
			return;
		}
		$this->zu = true;
		/** @psalm-suppress InvalidPropertyAssignmentValue nach dem Schließen benutzt sie niemand mehr */
		fclose($this->daten);
		/** @psalm-suppress InvalidPropertyAssignmentValue */
		fclose($this->verz);
	}

	public function entfernen(): void {
		$this->schliessen();
		@unlink(self::pfad($this->ordner, $this->nr, 'pack'));
		@unlink(self::pfad($this->ordner, $this->nr, 'verz'));
	}

	private static function pfad(string $ordner, string $nr, string $endung): string {
		return $ordner . '/offen-' . $nr . '.' . $endung;
	}

	/** @return resource */
	private static function auf(string $pfad, string $modus) {
		$h = @fopen($pfad, $modus);
		if ($h === false) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		return $h;
	}
}
