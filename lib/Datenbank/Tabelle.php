<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Eine Tabelle im neutralen Schema, Name ohne Präfix der Nextcloud */
final class Tabelle {
	private const MASCHINEN = ['', 'InnoDB', 'MyISAM', 'Aria', 'RocksDB'];
	private const ZEILENFORMATE = ['', 'Dynamic', 'Compressed', 'Compact', 'Redundant'];

	/**
	 * @param list<Spalte> $spalten
	 * @param list<Index> $indexe
	 * @param list<Fremdschluessel> $fremdschluessel
	 * @param int $naechster nächster Wert der zählenden Spalte, 0 = keine
	 * @param string $maschine Speichermaschine (MySQL/MariaDB)
	 * @param bool $ohneRowid SQLite: WITHOUT ROWID
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $spalten,
		public readonly array $indexe = [],
		public readonly array $fremdschluessel = [],
		public readonly int $naechster = 0,
		public readonly string $maschine = '',
		public readonly string $zeilenformat = '',
		public readonly string $sortierung = '',
		public readonly string $kommentar = '',
		public readonly bool $ohneRowid = false,
	) {
		Name::pruefen($name);
		$namen = array_map(static fn (Spalte $s): string => mb_strtolower($s->name, 'UTF-8'), $spalten);
		if ($spalten === [] || count($spalten) > 1600 || count(array_unique($namen)) !== count($namen)
			|| !in_array($maschine, self::MASCHINEN, true) || !in_array($zeilenformat, self::ZEILENFORMATE, true)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, $name);
		}
		foreach ($indexe as $i) {
			foreach ($i->namen() as $n) {
				$this->spalte($n);
			}
		}
	}

	/** @param list<Spalte> $spalten */
	public function mitSpalten(array $spalten): self {
		return new self($this->name, $spalten, $this->indexe, $this->fremdschluessel, $this->naechster, $this->maschine, $this->zeilenformat,
			$this->sortierung, $this->kommentar, $this->ohneRowid);
	}

	public function spalte(string $name): Spalte {
		foreach ($this->spalten as $s) {
			if ($s->name === $name) {
				return $s;
			}
		}
		throw new DatenbankFehler(DatenbankFehler::INHALT, $this->name);
	}

	public function primaer(): ?Index {
		foreach ($this->indexe as $i) {
			if ($i->primaer) {
				return $i;
			}
		}
		return null;
	}

	public function zaehlspalte(): ?Spalte {
		foreach ($this->spalten as $s) {
			if ($s->zaehlt) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * Spalten, nach denen seitenweise gelesen werden kann: Primärschlüssel oder ein eindeutiger Index ohne NULL. Leer =
	 * keine, die Tabelle wird am Stück gelesen. Gleitkommazahlen und fremde Typen vergleichen nicht verlässlich.
	 *
	 * @return list<string>
	 */
	public function schluessel(): array {
		$indexe = $this->indexe;
		usort($indexe, static fn (Index $a, Index $b): int => $b->primaer <=> $a->primaer);
		foreach ($indexe as $i) {
			if (!$i->eindeutig || $i->bedingung !== '') {
				continue;
			}
			foreach ($i->spalten as $s) {
				$sp = $this->spalte($s['name']);
				if ($s['laenge'] > 0 || $sp->nullErlaubt || in_array($sp->art, [Spalte::GLEIT, Spalte::FREMD, Spalte::JSON], true)) {
					continue 2;
				}
			}
			return $i->namen();
		}
		return [];
	}

	/** @return array<string, mixed> */
	public function alsArray(): array {
		return array_filter([
			'name' => $this->name,
			'spalten' => array_map(static fn (Spalte $s): array => $s->alsArray(), $this->spalten),
			'indexe' => array_map(static fn (Index $i): array => $i->alsArray(), $this->indexe),
			'fremdschluessel' => array_map(static fn (Fremdschluessel $f): array => $f->alsArray(), $this->fremdschluessel),
			'naechster' => $this->naechster,
			'maschine' => $this->maschine,
			'zeilenformat' => $this->zeilenformat,
			'sortierung' => $this->sortierung,
			'kommentar' => $this->kommentar,
			'ohne_rowid' => $this->ohneRowid,
		]);
	}

	/** @param array<array-key, mixed> $a */
	public static function ausArray(array $a): self {
		return new self(
			Feld::text($a, 'name'),
			array_map(static fn (array $s): Spalte => Spalte::ausArray($s), Feld::felder($a, 'spalten', 2000)),
			array_map(static fn (array $i): Index => Index::ausArray($i), Feld::felder($a + ['indexe' => []], 'indexe', 500)),
			array_map(static fn (array $f): Fremdschluessel => Fremdschluessel::ausArray($f),
				Feld::felder($a + ['fremdschluessel' => []], 'fremdschluessel', 500)),
			max(0, Feld::zahlOderNull($a, 'naechster') ?? 0),
			Feld::textOderNull($a, 'maschine') ?? '',
			Feld::textOderNull($a, 'zeilenformat') ?? '',
			Feld::textOderNull($a, 'sortierung') ?? '',
			Feld::textOderNull($a, 'kommentar') ?? '',
			Feld::wahr($a, 'ohne_rowid'),
		);
	}
}
