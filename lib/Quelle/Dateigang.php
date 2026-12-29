<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Nachliste;

/**
 * Geht die Wurzeln (Daten, App-Ordner, Themes) durch und baut den Baum des neuen Stands. Der ganze Zwischenstand ist ein Stapel
 * angefangener Verzeichnisse und passt auch bei Millionen Dateien in wenige Hundert KB.
 */
final class Dateigang {
	/** @var list<Ordnerstufe> */
	private array $stapel = [];
	/** @var array<string, array{pfad: string, alt: ?string, baum: ?string, groesse: int, zahl: int}> */
	private array $wurzeln = [];
	private ?string $wurzel = null;
	/** @var array<array-key, mixed> Fortschritt in der gerade gelesenen Datei */
	private array $datei = [];
	/** @var array<string, int> */
	private array $zaehler = ['dateien' => 0, 'ordner' => 0, 'bytes' => 0, 'gelesen' => 0, 'gelesen_bytes' => 0, 'unveraendert' => 0];
	/** @var array<string, int> Regel => wie oft */
	private array $ausgeschlossen = [];
	/** @var array<string, list<string>> Regel => die ersten Pfade dazu */
	private array $beispiele = [];

	/**
	 * @param array<array-key, mixed> $stand aus stand() oder anfang()
	 * @param bool $voll alles neu lesen, auch Unverändertes
	 */
	public function __construct(
		private int $lauf,
		array $stand,
		private bool $voll,
		private Ausschluss $ausschluss,
		private BlockSenke $senke,
		private BaumLeser $leser,
		private Ordnerliste $liste,
		private Dateileser $dateileser,
		private Luecken $luecken,
		private Nachliste $nach,
	) {
		/** @var mixed $w */
		foreach (Zeile::feld($stand, 'wurzeln') as $k => $w) {
			if (is_array($w)) {
				$this->wurzeln[(string)$k] = ['pfad' => (string)base64_decode(Zeile::str($w, 'pfad'), true), 'alt' => Zeile::strOderNull($w, 'alt'),
					'baum' => Zeile::strOderNull($w, 'baum'), 'groesse' => Zeile::int($w, 'groesse'), 'zahl' => Zeile::int($w, 'zahl')];
			}
		}
		$this->wurzel = Zeile::strOderNull($stand, 'wurzel');
		/** @var mixed $s */
		foreach (Zeile::feld($stand, 'stapel') as $s) {
			if (is_array($s)) {
				$this->stapel[] = Ordnerstufe::aus($s, $senke);
			}
		}
		$this->datei = Zeile::feld($stand, 'datei');
		foreach (array_keys($this->zaehler) as $k) {
			$this->zaehler[$k] = Zeile::int(Zeile::feld($stand, 'zaehler'), $k);
		}
		foreach (array_keys(Zeile::feld($stand, 'ausgeschlossen')) as $k) {
			$this->ausgeschlossen[(string)$k] = Zeile::int(Zeile::feld($stand, 'ausgeschlossen'), (string)$k);
			$this->beispiele[(string)$k] = Zeile::texte(Zeile::feld($stand, 'beispiele'), (string)$k);
		}
	}

	/**
	 * Anfangsstand.
	 *
	 * @param array<string, string> $wurzeln Schlüssel => absoluter Pfad
	 * @param array<array-key, mixed> $alte Wurzeln des letzten Stands
	 * @return array<string, mixed>
	 */
	public static function anfang(array $wurzeln, array $alte): array {
		$w = [];
		foreach ($wurzeln as $k => $pfad) {
			$alt = Zeile::feld($alte, $k);
			$w[$k] = ['pfad' => base64_encode($pfad), 'alt' => Zeile::strOderNull($alt, 'baum'), 'baum' => null, 'groesse' => 0, 'zahl' => 0];
		}
		return ['wurzeln' => $w, 'wurzel' => null, 'stapel' => [], 'datei' => [], 'zaehler' => [], 'ausgeschlossen' => [], 'beispiele' => []];
	}

	/** @return array<string, mixed> */
	public function stand(): array {
		$w = [];
		foreach ($this->wurzeln as $k => $x) {
			$w[$k] = ['pfad' => base64_encode($x['pfad'])] + $x;
		}
		return ['wurzeln' => $w, 'wurzel' => $this->wurzel, 'stapel' => array_map(static fn (Ordnerstufe $s): array => $s->stand(), $this->stapel),
			'datei' => $this->datei, 'zaehler' => $this->zaehler, 'ausgeschlossen' => $this->ausgeschlossen, 'beispiele' => $this->beispiele];
	}

	/**
	 * Weitermachen, bis alles durch ist oder $weiter false liefert. $weiter wird nach jedem Eintrag und nach jedem gelesenen Block
	 * gerufen und darf dabei stand() sichern.
	 *
	 * @param \Closure(): bool $weiter
	 * @return bool true = alle Wurzeln fertig
	 */
	public function gehen(\Closure $weiter): bool {
		while (true) {
			if ($this->stapel === [] && !$this->naechsteWurzel()) {
				return true;
			}
			if (!$this->einEintrag($weiter) || !$weiter()) {
				return false;
			}
		}
	}

	private function oben(): Ordnerstufe {
		return $this->stapel[array_key_last($this->stapel) ?? 0] ?? throw new \LogicException('stapel');
	}

	private function naechsteWurzel(): bool {
		foreach ($this->wurzeln as $k => $w) {
			if ($w['baum'] === null) {
				$this->wurzel = $k;
				$this->stapel = [$this->stufe('', $w['alt'], $w['pfad'])];
				return true;
			}
		}
		$this->wurzel = null;
		return false;
	}

	private function stufe(string $name, ?string $alt, string $pfad): Ordnerstufe {
		$s = @lstat($pfad);
		return Ordnerstufe::neu($name, $alt, ['mtime' => $s['mtime'] ?? 0, 'ctime' => $s['ctime'] ?? 0, 'rechte' => ($s['mode'] ?? 0755) & 07777], $this->senke);
	}

	/** @param \Closure(): bool $weiter */
	private function einEintrag(\Closure $weiter): bool {
		$oben = $this->oben();
		$wurzel = (string)$this->wurzel;
		$teile = [];
		foreach ($this->stapel as $i => $s) {
			if ($i > 0) {
				$teile[] = $s->name;
			}
		}
		$rel = implode('/', $teile);
		$ordner = $this->wurzeln[$wurzel]['pfad'] . ($rel === '' ? '' : '/' . $rel);
		try {
			$name = $oben->naechster($this->liste, $ordner);
		} catch (QuelleFehler) {
			clearstatcache(true, $ordner);
			$this->luecken->merken($this->lauf, @lstat($ordner) === false && $rel !== '' ? Luecken::DATEI_WEG : Luecken::ORDNER_UNLESBAR, $wurzel . '/' . $rel);
			$name = null;
		}
		if ($name === null) {
			$this->ordnerFertig($oben, $wurzel);
			return true;
		}
		$relName = $rel === '' ? $name : $rel . '/' . $name;
		$pfad = $ordner . '/' . $name;
		$stat = $this->datei === [] ? @lstat($pfad) : false;
		if ($this->datei === [] && $stat === false) {
			clearstatcache(true, $pfad);
			$this->luecken->merken($this->lauf, Luecken::DATEI_WEG, $wurzel . '/' . $relName);
			$oben->erledigt($name);
			return true;
		}
		$modus = ($stat['mode'] ?? 0100000) & 0170000;
		$regel = $this->ausschluss->regel($wurzel, $relName, $modus === 0040000);
		if ($regel !== null) {
			$this->ausgeschlossen[$regel] = ($this->ausgeschlossen[$regel] ?? 0) + 1;
			// Neben den Ordnern der Nutzer soll jede Auslassung zu sehen sein, tiefer im Baum genügen Beispiele
			if (count($this->beispiele[$regel] ?? []) < ($rel === '' ? 100 : 10)) {
				$this->beispiele[$regel][] = mb_scrub($wurzel . '/' . $relName, 'UTF-8');
			}
			$oben->erledigt($name);
			return true;
		}
		if ($modus === 0040000) {
			$alt = $oben->alterEintrag($this->leser, $name);
			$this->stapel[] = $this->stufe($name, $alt['baum'] ?? null, $pfad);
			return true;
		}
		if ($modus === 0120000) {
			$this->luecken->merken($this->lauf, Luecken::VERWEIS, $wurzel . '/' . $relName);
			$ziel = @readlink($pfad);
			$oben->hinzu(['name' => $name, 'art' => 'link', 'groesse' => 0, 'mtime' => $stat['mtime'] ?? 0, 'ctime' => $stat['ctime'] ?? 0, 'inode' => 0, 'rechte' => 0777,
				'bloecke' => [], 'listen' => [], 'baum' => null, 'zahl' => 0, 'verweis' => $ziel === false ? '' : $ziel, 'unsicher' => false]);
			return true;
		}
		if ($modus !== 0100000) {
			$this->luecken->merken($this->lauf, Luecken::SONDERDATEI, $wurzel . '/' . $relName);
			$oben->erledigt($name);
			return true;
		}
		return $this->datei($oben, $wurzel, $relName, $name, $pfad, $stat === false ? [] : $stat, $weiter);
	}

	/** @param \Closure(): bool $weiter */
	private function datei(Ordnerstufe $oben, string $wurzel, string $relName, string $name, string $pfad, array $stat, \Closure $weiter): bool {
		if (!$this->voll && $stat !== []) {
			$alt = $oben->alterEintrag($this->leser, $name);
			if ($alt !== null && Dateileser::unveraendert($alt, $stat)) {
				$oben->hinzu(['rechte' => Zeile::int($stat, 'mode') & 07777] + $alt);
				$this->zaehler['unveraendert']++;
				$this->zaehler['dateien']++;
				$this->zaehler['bytes'] += $alt['groesse'];
				return true;
			}
		}
		$r = $this->dateileser->lesen($pfad, $name, $this->senke, $this->datei, function (int $bytes) use ($weiter): bool {
			$this->zaehler['gelesen_bytes'] += $bytes;
			return $weiter();
		});
		if ($r['ergebnis'] === 'pause') {
			return false;
		}
		$this->datei = [];
		$e = $r['eintrag'];
		if ($e === null) {
			$this->luecken->merken($this->lauf, match ($r['ergebnis']) {
				'weg' => Luecken::DATEI_WEG,
				'zu_gross' => Luecken::DATEI_ZU_GROSS,
				default => Luecken::DATEI_UNLESBAR,
			}, $wurzel . '/' . $relName);
			$oben->erledigt($name);
			return true;
		}
		if (!$r['stabil']) {
			$this->nach->merken($this->lauf, $wurzel, $relName);
		}
		$oben->hinzu($e);
		$this->zaehler['gelesen']++;
		$this->zaehler['dateien']++;
		$this->zaehler['bytes'] += $e['groesse'];
		return true;
	}

	private function ordnerFertig(Ordnerstufe $oben, string $wurzel): void {
		$e = $oben->fertig();
		array_pop($this->stapel);
		if ($this->stapel === []) {
			$this->wurzeln[$wurzel] = ['baum' => $e['baum'], 'groesse' => $e['groesse'], 'zahl' => $e['zahl']] + $this->wurzeln[$wurzel];
			return;
		}
		$this->oben()->hinzu($e);
		$this->zaehler['ordner']++;
	}
}
