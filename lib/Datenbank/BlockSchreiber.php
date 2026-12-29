<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockSenke;

/**
 * Sammelt Zeilen zu Blöcken. Geschnitten wird nach dem Inhalt der Zeile, nicht nach fester Größe: Kommt vorn eine Zeile
 * dazu, bleiben die Blöcke dahinter gleich und müssen am nächsten Tag nicht noch einmal übertragen werden.
 */
final class BlockSchreiber {
	private const MINDESTENS = 512 * 1024;
	/** Größte Zeile, die sich auch wieder einspielen lässt */
	public const ZEILE_HOECHSTENS = 256 * 1024 * 1024;

	private string $puffer = '';
	/** @var list<string> */
	private array $bloecke = [];
	private int $bytes = 0;

	/** @param 't'|'s' $art */
	public function __construct(
		private BlockSenke $senke,
		private string $art,
	) {
	}

	/** @param string $pruefwert Prüfwert der Zeile (roh), bestimmt die Schnittstelle */
	public function zeile(string $json, string $pruefwert): void {
		$laenge = strlen($json) + 1;
		if ($laenge > self::ZEILE_HOECHSTENS) {
			throw new DatenbankFehler(DatenbankFehler::ZEILE_ZU_GROSS);
		}
		if (strlen($this->puffer) + $laenge > BlockSenke::HOECHSTENS) {
			$this->leeren();
		}
		$this->bytes += $laenge;
		if ($laenge > BlockSenke::HOECHSTENS) {
			// Eine sehr große Zeile geht über mehrere Blöcke
			for ($i = 0; $i < $laenge - 1; $i += BlockSenke::HOECHSTENS) {
				$this->puffer = substr($json, $i, BlockSenke::HOECHSTENS);
				if ($i + BlockSenke::HOECHSTENS < $laenge - 1) {
					$this->leeren();
				}
			}
			if (strlen($this->puffer) === BlockSenke::HOECHSTENS) {
				$this->leeren();
			}
			$this->puffer .= "\n";
			$this->leeren();
			return;
		}
		$this->puffer .= $json;
		$this->puffer .= "\n";
		if (strlen($this->puffer) >= self::MINDESTENS && (ord($pruefwert[0]) | (ord($pruefwert[1]) & 0x03)) === 0) {
			$this->leeren();
		}
	}

	private function leeren(): void {
		if ($this->puffer !== '') {
			$this->bloecke[] = $this->senke->ablegen($this->art, $this->puffer);
			$this->puffer = '';
		}
	}

	/** @return list<string> Block-IDs in Reihenfolge */
	public function abschliessen(): array {
		$this->leeren();
		return $this->bloecke;
	}

	public function bytes(): int {
		return $this->bytes;
	}
}
