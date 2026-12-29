<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Geht alle Verweise eines Stands durch und markiert jeden gebrauchten Block mit der laufenden Aufräum-Epoche. Dabei zeigt sich,
 * ob etwas fehlt. Ein Verzeichnis bekommt seine Marke erst, wenn alles darunter markiert ist: Deshalb darf ein schon
 * markiertes übersprungen werden, auch nach einem Abbruch. Marke -Epoche heißt: gebraucht, aber darunter fehlt etwas.
 *
 * Ist ein Verzeichnis, ein Teil davon oder die Blockliste einer großen Datei nicht lesbar, geht es daneben weiter: Alles, was noch
 * erreichbar ist, bekommt seine Marke.
 */
class Verweisgang {
	private int $fehlend = 0;
	/** @var array<string, true> Schlüssel für Unerreichbar */
	private array $unlesbar = [];
	private bool $fremd = false;
	private ?Zeitbudget $budget = null;
	private int $epoche = 0;
	/** @var (\Closure(): void)|null */
	private ?\Closure $puls = null;

	public function __construct(
		private BaumLeser $leser,
		private Blockregister $register,
		private Schaden $schaden,
	) {
	}

	/** @param (\Closure(): void)|null $puls */
	public function pulsSetzen(?\Closure $puls): void {
		$this->puls = $puls;
	}

	/**
	 * @param array<string, mixed> $stand
	 * @return array{fertig: bool, fehlend: int, unlesbar: list<string>, fremd: bool} unlesbar = Stellen, unter denen unbekannt ist, was gebraucht wird; fremd = eine davon ist heil, aber in einem Format, das diese Fassung nicht kennt
	 * @throws ZielFehler
	 */
	public function markieren(array $stand, int $epoche, Zeitbudget $budget): array {
		$this->fehlend = 0;
		$this->unlesbar = [];
		$this->fremd = false;
		$this->budget = $budget;
		$this->epoche = $epoche;
		$fertig = true;
		try {
			foreach (array_chunk(self::direkteBloecke($stand), 500) as $ids) {
				$this->blaetter($ids);
			}
			/** @var mixed $w */
			foreach (Zeile::feld($stand, 'wurzeln') as $w) {
				$this->baum(is_array($w) ? Zeile::str($w, 'baum') : '');
			}
		} catch (Unterbrochen) {
			$fertig = false;
		}
		return ['fertig' => $fertig, 'fehlend' => $this->fehlend, 'unlesbar' => array_keys($this->unlesbar), 'fremd' => $this->fremd];
	}

	/**
	 * Lässt sich an einer dieser Stellen inzwischen wieder etwas lesen? Aus jedem Pack genügt eine, er kommt als Ganzes zurück.
	 *
	 * @param list<string> $stellen aus Unerreichbar::bloecke()
	 * @throws ZielFehler
	 */
	public function wiederLesbar(array $stellen): bool {
		foreach ($this->register->jePackEiner($stellen) as $id) {
			if ($this->puls !== null) {
				($this->puls)();
			}
			try {
				$this->leser->teilLesen($id);
				return true;
			} catch (AblageFehler) {
			}
		}
		return false;
	}

	/** Was unter diesem Block liegt, ist nicht zu erfahren */
	private function unlesbar(string $id, ?AblageFehler $e = null): false {
		if ($e !== null) {
			$this->schaden->beimLesen($e);
			$this->fremd = $this->fremd || !in_array($e->getMessage(), [AblageFehler::BLOCK_FEHLT, AblageFehler::BESCHAEDIGT], true);
		}
		$this->fehlend++;
		if (count($this->unlesbar) <= Unerreichbar::HOECHSTENS) {
			$this->unlesbar[Unerreichbar::BLOCK . substr($id, 0, 16)] = true;
		}
		return false;
	}

	/**
	 * Block-IDs, die im Stand selbst stehen: Konfiguration, Lückenliste und alles, was die Datenbank-Sicherung genannt hat.
	 *
	 * @param array<string, mixed> $stand
	 * @return list<string>
	 */
	private static function direkteBloecke(array $stand): array {
		$ids = [];
		$teile = [Zeile::feld($stand, 'datenbank'), Zeile::feld($stand, 'konfiguration'), Zeile::feld($stand, 'luecken')];
		array_walk_recursive($teile, static function (mixed $v) use (&$ids): void {
			if (is_string($v) && Namen::istId($v)) {
				$ids[$v] = true;
			}
		});
		/** @var array<string, true> $ids */
		return array_map('strval', array_keys($ids));
	}

	private function baum(string $id): bool {
		$m = $this->register->marken([$id])[$id] ?? null;
		if ($m === null) {
			return $this->unlesbar($id);
		}
		if ($m['ok'] && $m['marke'] === $this->epoche) {
			return true;
		}
		$ok = $m['ok'];
		try {
			$k = $this->leser->oeffnen($id);
			if ($k['block'] !== null) {
				$ok = $this->inhalt($k['block'], $id) && $ok;
			} else {
				foreach ($k['teile'] as $teil) {
					try {
						$ok = $this->teil($teil) && $ok;
					} catch (AblageFehler $e) {
						$ok = $this->unlesbar($teil, $e);
						$this->register->markieren([$teil], -$this->epoche);
					}
				}
			}
		} catch (AblageFehler $e) {
			$ok = $this->unlesbar($id, $e);
		}
		$this->register->markieren([$id], $ok ? $this->epoche : -$this->epoche);
		return $ok;
	}

	private function teil(string $id): bool {
		$m = $this->register->marken([$id])[$id] ?? null;
		if ($m === null) {
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, $id);
		}
		if ($m['ok'] && $m['marke'] === $this->epoche) {
			return true;
		}
		$ok = $this->inhalt($this->leser->teilLesen($id), $id) && $m['ok'];
		$this->register->markieren([$id], $ok ? $this->epoche : -$this->epoche);
		return $ok;
	}

	private function inhalt(string $block, string $stelle): bool {
		$ok = true;
		$ids = [];
		$ordner = [];
		$listen = [];
		foreach ($this->leser->teilEintraege($block, $stelle) as $e) {
			if ($e['baum'] !== null) {
				$ordner[] = $e['baum'];
			}
			foreach ($e['listen'] as $l) {
				$listen[] = $l;
			}
			foreach ($e['bloecke'] as $b) {
				$ids[] = $b;
			}
			if (count($ids) >= 500) {
				$ok = $this->blaetter($ids) && $ok;
				$ids = [];
			}
		}
		unset($block);
		$ok = $this->blaetter($ids) && $ok;
		foreach ($listen as $l) {
			$ok = $this->liste($l) && $ok;
		}
		$schon = $this->register->marken($ordner);
		foreach ($ordner as $o) {
			if (($schon[$o]['marke'] ?? 0) !== $this->epoche || !($schon[$o]['ok'] ?? false)) {
				$ok = $this->baum($o) && $ok;
			}
		}
		return $ok;
	}

	private function liste(string $id): bool {
		$ids = [];
		$ok = true;
		try {
			foreach ($this->leser->listenBloecke($id) as $b) {
				$ids[] = $b;
			}
		} catch (AblageFehler $e) {
			$ok = $this->unlesbar($id, $e);
		}
		$ok = $this->blaetter($ids) && $ok;
		return $this->blaetter([$id]) && $ok;
	}

	/** @param list<string> $ids */
	private function blaetter(array $ids): bool {
		if ($this->puls !== null) {
			($this->puls)();
		}
		if ($this->budget?->abgelaufen() === true) {
			throw new Unterbrochen();
		}
		if ($ids === []) {
			return true;
		}
		$ids = array_values(array_unique($ids));
		$marken = $this->register->marken($ids);
		$setzen = [];
		$fehlt = 0;
		foreach ($ids as $id) {
			$m = $marken[$id] ?? null;
			if ($m === null || !$m['ok']) {
				$fehlt++;
			}
			if ($m !== null && $m['marke'] !== $this->epoche) {
				$setzen[] = $id;
			}
		}
		$this->register->markieren($setzen, $this->epoche);
		$this->fehlend += $fehlt;
		return $fehlt === 0;
	}
}
