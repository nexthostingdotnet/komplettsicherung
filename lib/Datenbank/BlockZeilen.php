<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\BlockSenke;

/** Gegenstück zum BlockSchreiber: setzt aus Blöcken wieder Zeilen zusammen. */
final class BlockZeilen {
	/**
	 * @param 't'|'s' $art
	 * @param list<string> $bloecke
	 * @return \Generator<int, string>
	 */
	public static function lesen(BlockQuelle $quelle, string $art, array $bloecke): \Generator {
		$rest = '';
		foreach ($bloecke as $id) {
			$b = $quelle->holen($art, $id);
			if (strlen($b) > BlockSenke::HOECHSTENS || strlen($rest) + strlen($b) > BlockSchreiber::ZEILE_HOECHSTENS + BlockSenke::HOECHSTENS) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, 'block');
			}
			$ab = 0;
			while (($bis = strpos($b, "\n", $ab)) !== false) {
				yield $rest . substr($b, $ab, $bis - $ab);
				$rest = '';
				$ab = $bis + 1;
			}
			$rest .= substr($b, $ab);
		}
		if ($rest !== '') {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'block');
		}
	}
}
