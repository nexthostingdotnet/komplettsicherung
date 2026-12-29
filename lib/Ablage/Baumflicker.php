<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;

/**
 * Ersetzt oder entfernt einzelne Dateien in einem fertigen Baum. Gelesen und neu geschrieben werden nur die Verzeichnisse
 * auf dem Weg dorthin.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
final class Baumflicker {
	public function __construct(
		private BaumLeser $leser,
		private BlockSenke $senke,
	) {
	}

	/**
	 * @param array<array-key, mixed> $aenderungen Name => weitere Ebene (['kinder' => …]) oder neuer Eintrag (['neu' => Eintrag|null], null = Datei ist weg). Was es im Baum noch nicht gibt, kommt dazu
	 * @param int $rechte für Verzeichnisse, die dazukommen
	 * @return array{baum: string, groesse: int, zahl: int}
	 */
	public function flicken(?string $baumId, array $aenderungen, int $rechte = 0755): array {
		$s = new BaumSchreiber($this->senke);
		$groesse = 0;
		$zahl = 0;
		ksort($aenderungen, SORT_STRING);
		foreach ($this->gemischt($baumId, array_map('strval', array_keys($aenderungen))) as $name => $e) {
			$a = Zeile::feld($aenderungen, $name);
			if ($e === null) {
				$e = $this->neu($name, $a, $rechte);
			} elseif ($a !== []) {
				if ($e['art'] === 'ordner' && $e['baum'] !== null && isset($a['kinder'])) {
					$unten = $this->flicken($e['baum'], Zeile::feld($a, 'kinder'), $e['rechte']);
					$e = ['baum' => $unten['baum'], 'groesse' => $unten['groesse'], 'zahl' => $unten['zahl']] + $e;
				} else {
					// Datei erneut gelesen oder weg, oder aus einer Datei wurde ein Verzeichnis und umgekehrt
					$e = $this->neu($e['name'], $a, $rechte) ?? (isset($a['kinder']) || $e['art'] !== 'datei' ? $e : null);
				}
			}
			if ($e !== null) {
				$groesse += $e['groesse'];
				$zahl += $e['art'] === 'datei' ? 1 : $e['zahl'];
				$s->hinzu($e);
			}
		}
		return ['baum' => $s->fertig(), 'groesse' => $groesse, 'zahl' => $zahl];
	}

	/**
	 * Einträge des Baums und dazukommende Namen in einer Reihenfolge.
	 *
	 * @param list<string> $namen sortiert
	 * @return \Generator<string, Eintrag|null> null = gibt es im Baum noch nicht
	 */
	private function gemischt(?string $baumId, array $namen): \Generator {
		foreach ($baumId === null ? [] : $this->leser->roh($baumId) as $e) {
			while ($namen !== [] && strcmp($namen[0], $e['name']) <= 0) {
				$n = array_shift($namen);
				if ($n !== $e['name']) {
					yield $n => null;
				}
			}
			yield $e['name'] => $e;
		}
		foreach ($namen as $n) {
			yield $n => null;
		}
	}

	/** @return Eintrag|null null = nichts da, was hineingehört */
	private function neu(string $name, array $a, int $rechte): ?array {
		if (!isset($a['kinder'])) {
			/** @var Eintrag|null */
			return $a['neu'] ?? null;
		}
		$unten = $this->flicken(null, Zeile::feld($a, 'kinder'), $rechte);
		if ($unten['zahl'] === 0) {
			return null;
		}
		// Zeit 0: Der nächste Lauf vergleicht nur Dateien, und beim Zurückholen bleibt die Zeit des Anlegens
		return ['name' => $name, 'art' => 'ordner', 'groesse' => $unten['groesse'], 'mtime' => 0, 'ctime' => 0, 'inode' => 0, 'rechte' => $rechte,
			'bloecke' => [], 'listen' => [], 'baum' => $unten['baum'], 'zahl' => $unten['zahl'], 'verweis' => null, 'unsicher' => false];
	}
}
