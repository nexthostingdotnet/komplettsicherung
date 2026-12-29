<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Nachliste;

/**
 * Sucht nach dem Dateigang, was währenddessen an einen Ort kam, an dem er schon vorbei war. Wer eine Datei aus einem noch nicht
 * besuchten in einen schon besuchten Ordner verschiebt, hätte sie sonst in keinem von beiden: Sie fehlte im Stand, ohne dass es
 * jemand merkt.
 *
 * Verglichen werden nur Verzeichnisse, die sich seit einem Zeitpunkt geändert haben; nur dafür wird der neue Baum vom Ziel gelesen.
 * Was fehlt oder anders ist, kommt auf die Nachliste. Was inzwischen verschwunden ist, bleibt im Stand: Die Datenbank wurde vor den
 * Dateien gesichert und kennt es noch.
 *
 * @psalm-import-type Eintrag from Baumformat
 * @psalm-type Stufe = array{name: string, letzter: ?string, geaendert: bool, alles: bool, bekannt: bool, baum: ?string}
 */
class Nachgang {
	/** Zeitstempel sind je nach Dateisystem grob, und Uhren werden auch einmal zurückgestellt. Ein Verzeichnis zu viel kostet nur einen Vergleich */
	private const SPIEL = 60;
	/** So viele Nutzer werden einzeln genannt, danach gilt: alle */
	private const NUTZER = 200;

	/** @var array<int, \Generator<int, string>> */
	private array $namen = [];
	/** @var array<int, \Generator<int, Eintrag>> */
	private array $alte = [];
	/** @var array<int, Stufe> */
	private array $stapel = [];

	public function __construct(
		private Ordnerliste $liste,
		private BaumLeser $leser,
		private Nachliste $nach,
		private Nextcloudpfade $pfade,
	) {
	}

	/** Uhr des Dateisystems, denn mit ihr wird verglichen. Auf einem Netzlaufwerk geht sie anders als die dieses Servers. */
	public function jetzt(): int {
		$datei = $this->pfade->arbeitsordner() . '/zeit-' . bin2hex(random_bytes(8));
		$gut = @file_put_contents($datei, '1') === 1;
		clearstatcache(true, $datei);
		$zeit = @filemtime($datei);
		@unlink($datei);
		if (!$gut || $zeit === false) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		return $zeit - self::SPIEL;
	}

	/**
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf
	 * @param array<array-key, mixed> $wurzeln Wurzeln aus dem Dateigang (pfad base64, baum), am Ziel lesbar
	 * @param int $seit aus jetzt()
	 * @param \Closure(): bool $weiter wird nach jedem Eintrag gerufen, false = anhalten
	 * @return array{fertig: bool, stand: array<string, mixed>, gefunden: int, nutzer: list<string>} nutzer: Ordner im Datenverzeichnis, in denen sich etwas geändert hat, ['*'] = zu viele
	 */
	public function schritt(int $lauf, array $stand, array $wurzeln, int $seit, Ausschluss $ausschluss, \Closure $weiter): array {
		$fertige = Zeile::texte($stand, 'fertige');
		$gefunden = Zeile::int($stand, 'gefunden');
		$nutzer = array_fill_keys(Zeile::texte($stand, 'nutzer'), true);
		$this->stapel = [];
		$this->namen = [];
		$this->alte = [];
		/** @var mixed $s */
		foreach (Zeile::feld($stand, 'stapel') as $s) {
			if (is_array($s)) {
				$l = Zeile::strOderNull($s, 'letzter');
				$this->stapel[] = ['name' => (string)base64_decode(Zeile::str($s, 'name'), true), 'letzter' => $l === null ? null : (string)base64_decode($l, true),
					'geaendert' => Zeile::bool($s, 'geaendert'), 'alles' => Zeile::bool($s, 'alles'), 'bekannt' => Zeile::bool($s, 'bekannt'), 'baum' => Zeile::strOderNull($s, 'baum')];
			}
		}
		foreach (array_diff(array_map('strval', array_keys($wurzeln)), $fertige) as $k) {
			$w = Zeile::feld($wurzeln, $k);
			$pfad = (string)base64_decode(Zeile::str($w, 'pfad'), true);
			if (!$this->offen()) {
				$this->stapel[] = ['name' => '', 'letzter' => null, 'geaendert' => $this->neuer(@lstat($pfad), $seit), 'alles' => false, 'bekannt' => true, 'baum' => Zeile::strOderNull($w, 'baum')];
			}
			while ($this->offen()) {
				$gefunden += $this->einEintrag($lauf, $k, $pfad, $seit, $ausschluss, $nutzer);
				if ($this->offen() && !$weiter()) {
					return ['fertig' => false, 'stand' => ['fertige' => $fertige, 'gefunden' => $gefunden, 'nutzer' => self::namen($nutzer), 'stapel' => array_map(
						static fn (array $s): array => ['name' => base64_encode($s['name']), 'letzter' => $s['letzter'] === null ? null : base64_encode($s['letzter'])] + $s, $this->stapel)],
						'gefunden' => $gefunden, 'nutzer' => self::namen($nutzer)];
				}
			}
			$fertige[] = $k;
		}
		return ['fertig' => true, 'stand' => [], 'gefunden' => $gefunden, 'nutzer' => self::namen($nutzer)];
	}

	private function offen(): bool {
		return $this->stapel !== [];
	}

	/**
	 * @param array<array-key, true> $nutzer
	 * @return int wie viele Dateien auf die Nachliste kamen
	 */
	private function einEintrag(int $lauf, string $wurzel, string $basis, int $seit, Ausschluss $ausschluss, array &$nutzer): int {
		$i = count($this->stapel) - 1;
		$rel = implode('/', array_slice(array_column($this->stapel, 'name'), 1));
		$ordner = $basis . ($rel === '' ? '' : '/' . $rel);
		$name = $this->naechster($i, $ordner);
		if ($name === null) {
			array_pop($this->stapel);
			unset($this->namen[$i], $this->alte[$i]);
			return 0;
		}
		$oben = $this->stapel[$i] ?? throw new \LogicException('stapel');
		$this->stapel[$i]['letzter'] = $name;
		$stat = @lstat($ordner . '/' . $name);
		if ($stat === false) {
			return 0;
		}
		$relName = $rel === '' ? $name : $rel . '/' . $name;
		$modus = $stat['mode'] & 0170000;
		$vergleichen = $oben['geaendert'] || $oben['alles'];
		if ($modus === 0040000) {
			if ($ausschluss->regel($wurzel, $relName, true) !== null) {
				return 0;
			}
			$geaendert = $this->neuer($stat, $seit);
			$nutzerordner = explode('/', $relName, 2)[0];
			if ($geaendert && $wurzel === Nextcloudpfade::DATEN && !str_starts_with($nutzerordner, 'appdata_') && mb_check_encoding($nutzerordner, 'UTF-8')) {
				$nutzer[$nutzerordner] = true;
			}
			// Kam der Ordner selbst erst hierher, sagen die Zeiten der Ordner darin nichts: alles vergleichen
			$alles = $oben['alles'] || $vergleichen && ($stat['ctime'] >= $seit || ($this->alterEintrag($i, $name)['baum'] ?? null) === null);
			$this->stapel[] = ['name' => $name, 'letzter' => null, 'geaendert' => $geaendert, 'alles' => $alles, 'bekannt' => false, 'baum' => null];
			return 0;
		}
		if (!$vergleichen || $modus !== 0100000 || $ausschluss->regel($wurzel, $relName, false) !== null) {
			return 0;
		}
		$e = $this->alterEintrag($i, $name);
		if ($e !== null && $e['art'] === 'datei' && $e['groesse'] === $stat['size'] && $e['mtime'] === $stat['mtime'] && $e['ctime'] === $stat['ctime'] && $e['inode'] === $stat['ino']) {
			return 0;
		}
		$this->nach->merken($lauf, $wurzel, $relName);
		return 1;
	}

	/** @param array<array-key, int>|false $stat */
	private function neuer(array|false $stat, int $seit): bool {
		return $stat !== false && max($stat['mtime'] ?? 0, $stat['ctime'] ?? 0) >= $seit;
	}

	private function naechster(int $i, string $ordner): ?string {
		$letzter = $this->stapel[$i]['letzter'] ?? null;
		try {
			$namen = $this->namen[$i] ??= $this->liste->namen($ordner);
			while ($namen->valid()) {
				$n = $namen->current();
				if ($letzter === null || strcmp($n, $letzter) > 0) {
					return $n;
				}
				$namen->next();
			}
		} catch (QuelleFehler) {
			// Unlesbar: Das hat schon der Dateigang vermerkt. Inzwischen weg: nichts mehr zu finden
		}
		return null;
	}

	/**
	 * Eintrag im neuen Baum. Welcher Baum zu einem Verzeichnis gehört, wird erst nachgesehen, wenn es darauf ankommt.
	 *
	 * @return Eintrag|null
	 */
	private function alterEintrag(int $i, string $name): ?array {
		$s = $this->stapel[$i] ?? throw new \LogicException('stapel');
		if (!$s['bekannt']) {
			$s['baum'] = $this->alterEintrag($i - 1, $s['name'])['baum'] ?? null;
			$s['bekannt'] = true;
			$this->stapel[$i] = $s;
		}
		if ($s['baum'] === null) {
			return null;
		}
		$alte = $this->alte[$i] ??= $this->leser->roh($s['baum']);
		while ($alte->valid()) {
			$e = $alte->current();
			$v = strcmp($e['name'], $name);
			if ($v === 0) {
				return $e;
			}
			if ($v > 0) {
				return null;
			}
			$alte->next();
		}
		return null;
	}

	/**
	 * @param array<array-key, true> $nutzer
	 * @return list<string>
	 */
	private static function namen(array $nutzer): array {
		return isset($nutzer['*']) || count($nutzer) > self::NUTZER ? ['*'] : array_map('strval', array_keys($nutzer));
	}
}
