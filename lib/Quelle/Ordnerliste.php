<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Lauf\LaufFehler;

/**
 * Namen eines Verzeichnisses, sortiert nach Bytes. Bis 50.000 Namen wird im Speicher sortiert, darüber in Stücken auf der
 * Platte: Der Speicherbedarf hängt nicht an der Zahl der Dateien.
 */
class Ordnerliste {
	public function __construct(
		private Nextcloudpfade $pfade,
		private int $jeStueck = 50000,
	) {
	}

	/**
	 * @param string $pfad echter Pfad ohne Verweise
	 * @return \Generator<int, string>
	 * @throws QuelleFehler nicht lesbar, oder dort liegt inzwischen ein Verweis
	 */
	public function namen(string $pfad): \Generator {
		$h = @opendir($pfad);
		if ($h === false) {
			throw new QuelleFehler();
		}
		if (!Handort::stimmt($pfad, null)) {
			closedir($h);
			throw new QuelleFehler();
		}
		$namen = [];
		/** @var list<resource> $stuecke */
		$stuecke = [];
		try {
			while (($n = readdir($h)) !== false) {
				if ($n === '.' || $n === '..') {
					continue;
				}
				$namen[] = $n;
				if (count($namen) >= $this->jeStueck) {
					$stuecke[] = $this->auslagern($namen);
					$namen = [];
				}
			}
		} finally {
			closedir($h);
		}
		sort($namen, SORT_STRING);
		if ($stuecke === []) {
			yield from $namen;
			return;
		}
		$stuecke[] = $this->auslagern($namen);
		unset($namen);
		yield from $this->mischen($stuecke);
	}

	/**
	 * @param list<string> $namen
	 * @return resource
	 */
	private function auslagern(array $namen) {
		sort($namen, SORT_STRING);
		$datei = $this->pfade->arbeitsordner() . '/namen-' . bin2hex(random_bytes(8));
		$h = @fopen($datei, 'x+b');
		if ($h === false) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		// Sofort aus dem Verzeichnis nehmen: Nach einem Abbruch bleibt nichts liegen
		@unlink($datei);
		foreach (array_chunk($namen, 1000) as $teil) {
			$t = implode("\0", $teil) . "\0";
			if (@fwrite($h, $t) !== strlen($t)) {
				throw new LaufFehler(LaufFehler::ARBEITSORDNER);
			}
		}
		rewind($h);
		return $h;
	}

	/**
	 * @param list<resource> $stuecke
	 * @return \Generator<int, string>
	 */
	private function mischen(array $stuecke): \Generator {
		$heap = new Namenshaufen();
		foreach ($stuecke as $i => $h) {
			$n = stream_get_line($h, 65536, "\0");
			if ($n !== false && $n !== '') {
				$heap->insert([$n, $i]);
			}
		}
		while (!$heap->isEmpty()) {
			[$name, $i] = $heap->extract();
			yield $name;
			$n = isset($stuecke[$i]) ? stream_get_line($stuecke[$i], 65536, "\0") : false;
			if ($n !== false && $n !== '') {
				$heap->insert([$n, $i]);
			}
		}
		foreach ($stuecke as $h) {
			fclose($h);
		}
	}
}
