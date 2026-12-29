<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Prüfsumme über alle Zeilen einer Tabelle, unabhängig von der Reihenfolge: Datenbanken sortieren Textschlüssel
 * verschieden. Vier 32-Bit-Summen über die ersten 16 Byte von SHA-256 je Zeile. Erkennt Übertragungsfehler; gegen
 * absichtliche Änderungen schützt die Verschlüsselung der Blöcke.
 */
final class Zeilensumme {
	private int $a = 0;
	private int $b = 0;
	private int $c = 0;
	private int $d = 0;

	public function __construct(string $bisher = '') {
		if ($bisher !== '') {
			[$this->a, $this->b, $this->c, $this->d] = self::teile((string)hex2bin($bisher));
		}
	}

	/** @param string $pruefwert SHA-256 der Zeile, roh */
	public function dazu(string $pruefwert): void {
		[$a, $b, $c, $d] = self::teile($pruefwert);
		$this->a = ($this->a + $a) & 0xFFFFFFFF;
		$this->b = ($this->b + $b) & 0xFFFFFFFF;
		$this->c = ($this->c + $c) & 0xFFFFFFFF;
		$this->d = ($this->d + $d) & 0xFFFFFFFF;
	}

	public function hex(): string {
		return bin2hex(pack('N4', $this->a, $this->b, $this->c, $this->d));
	}

	/** @return array{int, int, int, int} */
	private static function teile(string $roh): array {
		/** @var array{1: int, 2: int, 3: int, 4: int} $t */
		$t = unpack('N4', $roh);
		return [$t[1], $t[2], $t[3], $t[4]];
	}
}
