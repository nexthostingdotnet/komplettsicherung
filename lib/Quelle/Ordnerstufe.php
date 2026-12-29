<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BaumSchreiber;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Db\Zeile;

/**
 * Ein angefangenes Verzeichnis auf dem Stapel des Dateigangs: die sortierten Namen, das gleiche Verzeichnis im letzten Stand und
 * der neue Baum. Gesichert wird nur, bis zu welchem Namen er schon steht; die Namen kommen nach einer Pause frisch von der Platte.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
final class Ordnerstufe {
	public int $groesse = 0;
	public int $zahl = 0;
	private ?string $letzter = null;
	/** @var \Generator<int, string>|null */
	private ?\Generator $namen = null;
	/** @var \Generator<int, Eintrag>|null */
	private ?\Generator $alte = null;

	/** @param array{mtime: int, ctime: int, rechte: int} $stat */
	private function __construct(
		public readonly string $name,
		private ?string $alt,
		private array $stat,
		private BaumSchreiber $schreiber,
	) {
	}

	/** @param array{mtime: int, ctime: int, rechte: int} $stat */
	public static function neu(string $name, ?string $altBaum, array $stat, BlockSenke $senke): self {
		return new self($name, $altBaum, $stat, new BaumSchreiber($senke));
	}

	/** @param array<array-key, mixed> $s */
	public static function aus(array $s, BlockSenke $senke): self {
		$o = new self((string)base64_decode(Zeile::str($s, 'name'), true), Zeile::strOderNull($s, 'alt'),
			['mtime' => Zeile::int($s, 'mtime'), 'ctime' => Zeile::int($s, 'ctime'), 'rechte' => Zeile::int($s, 'rechte')],
			BaumSchreiber::aus($senke, Zeile::feld($s, 'baum')));
		$l = Zeile::strOderNull($s, 'letzter');
		$o->letzter = $l === null ? null : (string)base64_decode($l, true);
		$o->groesse = Zeile::int($s, 'groesse');
		$o->zahl = Zeile::int($s, 'zahl');
		return $o;
	}

	/** @return array<string, mixed> */
	public function stand(): array {
		return ['name' => base64_encode($this->name), 'alt' => $this->alt, 'letzter' => $this->letzter === null ? null : base64_encode($this->letzter),
			'groesse' => $this->groesse, 'zahl' => $this->zahl, 'baum' => $this->schreiber->stand()] + $this->stat;
	}

	/**
	 * Nächster Name nach dem zuletzt erledigten, null = Verzeichnis fertig.
	 *
	 * @throws QuelleFehler
	 */
	public function naechster(Ordnerliste $liste, string $pfad): ?string {
		$this->namen ??= $liste->namen($pfad);
		while ($this->namen->valid()) {
			$n = $this->namen->current();
			if ($this->letzter === null || strcmp($n, $this->letzter) > 0) {
				return $n;
			}
			$this->namen->next();
		}
		return null;
	}

	/** Name ist erledigt, mit oder ohne Eintrag im neuen Baum */
	public function erledigt(string $name): void {
		$this->letzter = $name;
	}

	/** @param Eintrag $e */
	public function hinzu(array $e): void {
		$this->schreiber->hinzu($e);
		$this->groesse += $e['groesse'];
		$this->zahl += $e['art'] === 'datei' ? 1 : $e['zahl'];
		$this->letzter = $e['name'];
	}

	/**
	 * Eintrag gleichen Namens im letzten Stand. Beide Listen sind sortiert und laufen nebeneinander her.
	 *
	 * @return Eintrag|null
	 * @throws AblageFehler im letzten Stand ist hier etwas nicht mehr heil. Nur diese Dateien neu zu lesen reicht nicht: Ihre Blöcke gälten weiter als vorhanden
	 */
	public function alterEintrag(BaumLeser $leser, string $name): ?array {
		if ($this->alt === null) {
			return null;
		}
		$this->alte ??= $leser->roh($this->alt);
		while ($this->alte->valid()) {
			$e = $this->alte->current();
			$v = strcmp($e['name'], $name);
			if ($v === 0) {
				return $e;
			}
			if ($v > 0) {
				return null;
			}
			$this->alte->next();
		}
		return null;
	}

	/** @return Eintrag */
	public function fertig(): array {
		return [
			'name' => $this->name, 'art' => 'ordner', 'groesse' => $this->groesse, 'mtime' => $this->stat['mtime'], 'ctime' => $this->stat['ctime'],
			'inode' => 0, 'rechte' => $this->stat['rechte'], 'bloecke' => [], 'listen' => [], 'baum' => $this->schreiber->fertig(),
			'zahl' => $this->zahl, 'verweis' => null, 'unsicher' => false,
		];
	}
}
