<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Dateien;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Einen Stand durchblättern. Pfade beginnen mit dem Schlüssel der Wurzel: „daten/alice/files/…“, „apps/0/…“, „themes/…“.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class Stoebern {
	private const JE_SEITE = 500;

	/** Stelle im Fehler, wenn der Stand den Pfad nicht enthält. Fehlt dagegen ein Block, steht dort dessen Kennung */
	public const PFAD = 'pfad';

	/** @var array{0: string, 1: array<array-key, mixed>}|null zuletzt gelesener Stand */
	private ?array $stand = null;

	public function __construct(
		private Staende $staende,
		private BaumLeser $leser,
	) {
	}

	/**
	 * Inhalt eines Ordners, seitenweise. Leerer Pfad = die Wurzeln.
	 *
	 * @psalm-api Oberfläche
	 * @param string|null $nach Name des letzten Eintrags der vorigen Seite
	 * @return array{eintraege: list<array{name: string, pfad: string, art: 'datei'|'ordner'|'link', groesse: int, mtime: int, zahl: int}>, weiter: ?string}
	 * @throws \InvalidArgumentException Pfad nicht erlaubt
	 * @throws AblageFehler BLOCK_FEHLT auch dann, wenn es den Pfad im Stand nicht gibt
	 * @throws ZielFehler
	 */
	public function blaettern(string $stand, string $pfad = '', ?string $nach = null, int $zahl = 100): array {
		$zahl = max(1, min(self::JE_SEITE, $zahl));
		$aus = [];
		$letzter = null;
		if ($pfad === '') {
			foreach (array_map('strval', array_keys($this->wurzeln($stand))) as $k) {
				$w = Zeile::feld($this->wurzeln($stand), $k);
				$aus[] = ['name' => $k, 'pfad' => $k, 'art' => 'ordner', 'groesse' => Zeile::int($w, 'groesse'), 'mtime' => 0, 'zahl' => Zeile::int($w, 'zahl')];
			}
			return ['eintraege' => $aus, 'weiter' => null];
		}
		$baum = $this->finden($stand, $pfad)['baum'] ?? throw new AblageFehler(AblageFehler::BLOCK_FEHLT, self::PFAD);
		foreach ($this->leser->roh($baum) as $e) {
			if ($nach !== null && strcmp($e['name'], $nach) <= 0) {
				continue;
			}
			if (count($aus) >= $zahl) {
				return ['eintraege' => $aus, 'weiter' => $letzter];
			}
			$letzter = $e['name'];
			$aus[] = ['name' => $e['name'], 'pfad' => $pfad . '/' . $e['name'], 'art' => $e['art'], 'groesse' => $e['groesse'], 'mtime' => $e['mtime'],
				'zahl' => $e['art'] === 'datei' ? 1 : $e['zahl']];
		}
		return ['eintraege' => $aus, 'weiter' => null];
	}

	/**
	 * Eintrag zu einem Pfad. Für die Wurzel selbst ein Ordner ohne Namen.
	 *
	 * @return Eintrag
	 * @throws \InvalidArgumentException Pfad nicht erlaubt
	 * @throws AblageFehler BLOCK_FEHLT mit der Stelle PFAD, wenn es ihn nicht gibt
	 * @throws ZielFehler
	 */
	public function finden(string $stand, string $pfad): array {
		[$wurzel, $teile] = self::zerlegen($pfad);
		$w = Zeile::feld($this->wurzeln($stand), $wurzel);
		$baum = Zeile::str($w, 'baum');
		if ($baum === '') {
			throw new AblageFehler(AblageFehler::BLOCK_FEHLT, self::PFAD);
		}
		if ($teile === []) {
			return ['name' => '', 'art' => 'ordner', 'groesse' => Zeile::int($w, 'groesse'), 'mtime' => 0, 'ctime' => 0, 'inode' => 0, 'rechte' => 0755,
				'bloecke' => [], 'listen' => [], 'baum' => $baum, 'zahl' => Zeile::int($w, 'zahl'), 'verweis' => null, 'unsicher' => false];
		}
		return $this->leser->finden($baum, $teile) ?? throw new AblageFehler(AblageFehler::BLOCK_FEHLT, self::PFAD);
	}

	/**
	 * Wurzel und Teile darunter. „apps/0“ ist eine Wurzel aus zwei Teilen.
	 *
	 * @return array{0: string, 1: list<string>}
	 * @throws \InvalidArgumentException
	 */
	public static function zerlegen(string $pfad): array {
		$teile = Pfad::teile($pfad);
		$wurzel = array_shift($teile) ?? throw new \InvalidArgumentException('pfad');
		if ($wurzel === 'apps') {
			$wurzel .= '/' . (array_shift($teile) ?? throw new \InvalidArgumentException('pfad'));
		}
		return [$wurzel, $teile];
	}

	/** @return array<array-key, mixed> */
	private function wurzeln(string $stand): array {
		if ($this->stand === null || $this->stand[0] !== $stand) {
			$this->stand = [$stand, Zeile::feld($this->staende->lesen($stand), 'wurzeln')];
		}
		return $this->stand[1];
	}
}
