<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\ZielQuelle;

/** Speicherziel im RAM. Kann nach einer festgelegten Zahl von Aufrufen „sterben“ oder Fehler liefern. */
class RamZiel implements Speicherziel, ZielQuelle {
	/** @var array<string, string> */
	public array $dateien = [];
	/** @var list<string> Protokoll: „schreiben name“, „loeschen name“, „lesen name“ */
	public array $protokoll = [];
	public int $aufrufe = 0;
	/** Beim wievielten Aufruf der Prozess stirbt, 0 = nie */
	public int $todBei = 0;
	/** Stirbt vor (false) oder nach (true) der Wirkung des Aufrufs */
	public bool $todDanach = false;
	/** Wirft diesen Fehler so oft */
	public ?string $fehler = null;
	public int $fehlerZahl = 0;
	/** @var array{belegt: ?int, gesamt: ?int} */
	public array $platz = ['belegt' => null, 'gesamt' => null];
	/** So oft geht Löschen oder Überschreiben noch, dann lehnt das Ziel es wie bei vollem Papierkorb ab; null = immer */
	public ?int $papierkorb = null;
	public bool $voll = false;
	/** Dateien ab dieser Größe passen nicht mehr */
	public ?int $vollAb = null;
	/** So viele Bytes passen insgesamt hinein; null = unbegrenzt */
	public ?int $grenze = null;
	/** @var array<string, true> liegt da, fehlt aber in der Auflistung */
	public array $verschwiegen = [];
	/** In Dateien ab dieser Größe kippt beim Schreiben ein Byte */
	public ?int $verdirbt = null;
	/** @var array{int, \Closure(): void}|null beim wievielten Aufruf ab jetzt etwas anderes dazwischenkommt */
	public ?array $beiAufruf = null;
	/** @var (\Closure(string): void)|null bei jeder Datei, die ganz gelesen wird, etwa weil dabei Zeit vergeht */
	public ?\Closure $beimLesen = null;
	/** @var (\Closure(string): void)|null vor jedem Löschen, etwa weil das Ziel es ablehnt */
	public ?\Closure $beimLoeschen = null;
	public Leben $leben;

	public function __construct() {
		$this->leben = new Leben();
	}

	public function oeffnen(): Speicherziel {
		return $this;
	}

	private function vor(bool $aendert = false): bool {
		$this->leben->pruefen();
		$this->aufrufe++;
		if ($this->beiAufruf !== null && --$this->beiAufruf[0] === 0) {
			$tun = $this->beiAufruf[1];
			$this->beiAufruf = null;
			$tun();
		}
		if ($this->fehlerZahl > 0 && $this->fehler !== null) {
			$this->fehlerZahl--;
			throw new ZielFehler($this->fehler);
		}
		if ($this->todBei !== 0 && $this->aufrufe === $this->todBei) {
			if (!$this->todDanach || !$aendert) {
				$this->leben->sterben();
			}
			return true;
		}
		return false;
	}

	private function verdraengen(string $name): void {
		if ($this->papierkorb !== null && isset($this->dateien[$name]) && $this->papierkorb-- <= 0) {
			$this->papierkorb = 0;
			throw new ZielFehler(ZielFehler::VOLL);
		}
	}

	private function nach(bool $sterben): void {
		if ($sterben) {
			$this->leben->sterben();
		}
	}

	public function schreiben(string $name, string $inhalt): void {
		$t = $this->vor(true);
		if ($this->voll || ($this->grenze !== null && $this->belegt() - strlen($this->dateien[$name] ?? '') + strlen($inhalt) > $this->grenze) || ($this->vollAb !== null && strlen($inhalt) >= $this->vollAb)) {
			throw new ZielFehler(ZielFehler::VOLL);
		}
		$this->verdraengen($name);
		$this->protokoll[] = 'schreiben ' . $name;
		if ($this->verdirbt !== null && strlen($inhalt) >= $this->verdirbt) {
			$inhalt[1000] = chr(ord($inhalt[1000]) ^ 1);
		}
		$this->dateien[$name] = $inhalt;
		$this->nach($t);
	}

	public function lesen(string $name): string {
		$this->vor();
		$this->protokoll[] = 'lesen ' . $name;
		return $this->dateien[$name] ?? throw new ZielFehler(ZielFehler::FEHLT);
	}

	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$this->vor();
		$this->protokoll[] = 'lesen ' . $name;
		$t = substr($this->dateien[$name] ?? throw new ZielFehler(ZielFehler::FEHLT), $ab, $laenge);
		if (strlen($t) !== $laenge) {
			throw new ZielFehler(ZielFehler::FEHLT);
		}
		if ($ab === 0 && $laenge === strlen($this->dateien[$name]) && $this->beimLesen !== null) {
			($this->beimLesen)($name);
		}
		return $t;
	}

	public function groesse(string $name): ?int {
		$this->vor();
		return isset($this->dateien[$name]) ? strlen($this->dateien[$name]) : null;
	}

	public function auflisten(string $ordner): \Generator {
		$this->vor();
		foreach ($this->dateien as $name => $inhalt) {
			if (str_starts_with((string)$name, $ordner . '/') && !isset($this->verschwiegen[$name])) {
				yield (string)$name => strlen($inhalt);
			}
		}
	}

	public function loeschen(string $name): void {
		$t = $this->vor(true);
		if ($this->beimLoeschen !== null) {
			($this->beimLoeschen)($name);
		}
		$this->verdraengen($name);
		$this->protokoll[] = 'loeschen ' . $name;
		unset($this->dateien[$name]);
		$this->nach($t);
	}

	public function platz(): array {
		return $this->platz;
	}

	public function schliessen(): void {
	}

	public function belegt(): int {
		return array_sum(array_map('strlen', $this->dateien));
	}

	/** @return list<string> */
	public function namen(string $ordner): array {
		return array_values(array_filter(array_map('strval', array_keys($this->dateien)), static fn (string $n): bool => str_starts_with($n, $ordner . '/')));
	}
}
