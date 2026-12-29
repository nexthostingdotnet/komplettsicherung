<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Db\Zeile;

/**
 * Liest eine Datei in Blöcken von 4 MiB. Der Fortschritt lässt sich mitten in der Datei sichern. Ob sie sich währenddessen
 * verändert hat, zeigt der Vergleich von Größe, mtime, ctime und Inode vor und nach dem Lesen. Bevor das erste Byte gelesen wird, steht
 * fest, dass die offene Datei wirklich unter diesem Pfad liegt und kein Verweis untergeschoben wurde.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class Dateileser {
	/**
	 * Bei weniger Abstand zur letzten Änderung sagt die Zeit nichts: Dateisysteme zählen teils nur Sekunden, und nach einem kleinen Rückwärtssprung
	 * der Uhr bekommt eine neue Änderung denselben Zeitstempel wie die gelesene. So eine Datei wird beim nächsten Mal noch einmal gelesen.
	 */
	private const UNSICHER = 60;
	/** So oft öffnen, wenn die Datei dabei gerade ersetzt wird */
	private const VERSUCHE = 5;

	/**
	 * @param array<array-key, mixed> $fortschritt leer am Anfang; wird fortgeschrieben
	 * @param \Closure(int): bool $weiter nach jedem Block mit dessen Größe; false = Zeit ist um, Fortschritt behalten
	 * @return array{ergebnis: 'fertig'|'pause'|'weg'|'unlesbar'|'zu_gross', stabil: bool, eintrag: ?Eintrag}
	 */
	public function lesen(string $pfad, string $name, BlockSenke $senke, array &$fortschritt, \Closure $weiter): array {
		$auf = self::oeffnen($pfad);
		if (is_string($auf)) {
			return self::ergebnis($auf);
		}
		['h' => $h, 'stat' => $offen] = $auf;
		try {
			if ($offen['size'] > BlockSenke::HOECHSTENS * Baumformat::JE_LISTE * Baumformat::LISTEN_HOECHSTENS) {
				return self::ergebnis('zu_gross');
			}
			$kennung = self::kennung($offen);
			if (Zeile::str($fortschritt, 'kennung') !== $kennung) {
				// Anfang, oder die Datei ist seit der Pause eine andere geworden
				$fortschritt = ['kennung' => $kennung, 'ab' => 0, 'bloecke' => [], 'listen' => [], 'seit' => time()];
			}
			$ziel = $offen['size'];
			$ab = Zeile::int($fortschritt, 'ab');
			$bloecke = Zeile::texte($fortschritt, 'bloecke');
			$listen = Zeile::texte($fortschritt, 'listen');
			if ($ab > 0 && fseek($h, $ab) !== 0) {
				return self::ergebnis('unlesbar');
			}
			$kurz = false;
			while ($ab < $ziel) {
				$menge = min(BlockSenke::HOECHSTENS, $ziel - $ab);
				$block = @stream_get_contents($h, $menge);
				if ($block === false || ($block === '' && !feof($h))) {
					return self::ergebnis('unlesbar');
				}
				if ($block === '') {
					$kurz = true;
					break;
				}
				$n = strlen($block);
				$bloecke[] = $senke->ablegen('d', $block);
				unset($block);
				$ab += $n;
				if (count($bloecke) >= Baumformat::JE_LISTE) {
					$listen[] = self::liste($senke, $bloecke);
					$bloecke = [];
				}
				$fortschritt = ['kennung' => $kennung, 'ab' => $ab, 'bloecke' => $bloecke, 'listen' => $listen, 'seit' => Zeile::int($fortschritt, 'seit')];
				if ($n < $menge) {
					$kurz = true;
					break;
				}
				if (!$weiter($n) && $ab < $ziel) {
					return self::ergebnis('pause');
				}
			}
			$nachher = fstat($h);
			clearstatcache(true, $pfad);
			$dort = @lstat($pfad);
		} finally {
			fclose($h);
		}
		if ($listen !== [] || count($bloecke) > Baumformat::DIREKT) {
			if ($bloecke !== []) {
				$listen[] = self::liste($senke, $bloecke);
			}
			$bloecke = [];
		}
		$stabil = !$kurz && $nachher !== false && $dort !== false && self::kennung($nachher) === $kennung && self::kennung($dort) === $kennung;
		$seit = Zeile::int($fortschritt, 'seit');
		$fortschritt = [];
		return ['ergebnis' => 'fertig', 'stabil' => $stabil, 'eintrag' => [
			'name' => $name,
			'art' => 'datei',
			'groesse' => $ab,
			'mtime' => $offen['mtime'],
			'ctime' => $offen['ctime'],
			'inode' => $offen['ino'],
			'rechte' => $offen['mode'] & 07777,
			'bloecke' => $bloecke,
			'listen' => $listen,
			'baum' => null,
			'zahl' => 0,
			'verweis' => null,
			'unsicher' => !$stabil || max($offen['mtime'], $offen['ctime']) >= $seit - self::UNSICHER,
		]];
	}

	/**
	 * Öffnen und feststellen, dass es die Datei an diesem Pfad ist.
	 *
	 * @return array{h: resource, stat: array{dev: int, ino: int, mode: int, size: int, mtime: int, ctime: int, ...}}|'weg'|'unlesbar'
	 */
	private static function oeffnen(string $pfad): array|string {
		for ($i = 0; $i < self::VERSUCHE; $i++) {
			clearstatcache(true, $pfad);
			$vorher = @lstat($pfad);
			if ($vorher === false) {
				return 'weg';
			}
			if (!self::istDatei($vorher['mode'])) {
				return 'unlesbar';
			}
			// n: Ein inzwischen untergeschobenes Rohr (FIFO) ließe das Öffnen sonst für immer warten
			$h = @fopen($pfad, 'rbn');
			if ($h === false) {
				clearstatcache(true, $pfad);
				return @lstat($pfad) === false ? 'weg' : 'unlesbar';
			}
			$stat = fstat($h);
			if ($stat !== false && self::istDatei($stat['mode']) && $stat['dev'] === $vorher['dev'] && $stat['ino'] === $vorher['ino']
				&& Handort::stimmt($pfad, $stat)) {
				return ['h' => $h, 'stat' => $stat];
			}
			fclose($h);
		}
		return 'unlesbar';
	}

	/** Gleiche Größe, Zeiten und Inode wie im letzten Stand? Dann wird nicht neu gelesen. */
	public static function unveraendert(array $eintrag, array $stat): bool {
		return ($eintrag['art'] ?? null) === 'datei' && ($eintrag['unsicher'] ?? true) === false
			&& ($eintrag['groesse'] ?? null) === ($stat['size'] ?? false) && ($eintrag['mtime'] ?? null) === ($stat['mtime'] ?? false)
			&& ($eintrag['ctime'] ?? null) === ($stat['ctime'] ?? false) && ($eintrag['inode'] ?? null) === ($stat['ino'] ?? false);
	}

	public static function istDatei(int $modus): bool {
		return ($modus & 0170000) === 0100000;
	}

	/** @param array{size: int, mtime: int, ctime: int, ino: int, ...} $s */
	private static function kennung(array $s): string {
		return $s['size'] . ':' . $s['mtime'] . ':' . $s['ctime'] . ':' . $s['ino'];
	}

	/** @param list<string> $bloecke */
	private static function liste(BlockSenke $senke, array $bloecke): string {
		return $senke->ablegen('b', Baumformat::kopf('liste') . implode("\n", $bloecke) . "\n");
	}

	/**
	 * @param 'pause'|'weg'|'unlesbar'|'zu_gross' $was
	 * @return array{ergebnis: 'pause'|'weg'|'unlesbar'|'zu_gross', stabil: false, eintrag: null}
	 */
	private static function ergebnis(string $was): array {
		return ['ergebnis' => $was, 'stabil' => false, 'eintrag' => null];
	}
}
