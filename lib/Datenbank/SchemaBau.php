<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Baut die Befehle, die eine Tabelle aus dem neutralen Schema anlegen. Bei gleicher Datenbankart mit dem Typ der Quelle,
 * sonst mit dem Typ, den Nextcloud auf der neuen Art verwendet. Jeder Typ und jeder Name wird vorher geprüft.
 */
abstract class SchemaBau {
	/** @var array<string, true> schon vergebene Indexnamen (PostgreSQL und SQLite: einmal je Datenbank) */
	private array $vergeben = [];
	/** @var list<array{art: string, tabelle: string}> */
	private array $hinweise = [];

	public function __construct(
		protected Verbindung $db,
		protected bool $gleicheArt,
	) {
	}

	public static function fuer(Verbindung $db, bool $gleicheArt): self {
		return match ($db->art) {
			Verbindung::MYSQL => new SchemaBauMysql($db, $gleicheArt),
			Verbindung::PGSQL => new SchemaBauPgsql($db, $gleicheArt),
			Verbindung::SQLITE => new SchemaBauSqlite($db, $gleicheArt),
		};
	}

	/** @return list<array{art: string, tabelle: string}> */
	public function hinweise(): array {
		return $this->hinweise;
	}

	protected function hinweis(string $art, string $tabelle): void {
		$this->hinweise[] = ['art' => $art, 'tabelle' => $tabelle];
	}

	/**
	 * CREATE TABLE mit Primärschlüssel
	 *
	 * @param string $ort schon maskierter Name der neuen Tabelle
	 * @param int $zeilen so viele Zeilen kommen hinein
	 * @return list<string>
	 */
	abstract public function anlegen(Tabelle $t, string $ort, int $zeilen): array;

	/**
	 * Übrige Indexe, nach dem Füllen
	 *
	 * @return list<string>
	 */
	public function indexe(Tabelle $t, string $ort): array {
		$aus = [];
		foreach ($this->brauchbar($t) as $i) {
			$aus[] = $this->index($t, $i, $ort);
		}
		return $aus;
	}

	/**
	 * Indexe außer dem Primärschlüssel, die es auf dieser Datenbankart geben kann. Ein Teilindex darf nie zum vollen
	 * werden: Er würde Zeilen als doppelt ablehnen, die es in der Quelle gibt.
	 *
	 * @return list<Index>
	 */
	protected function brauchbar(Tabelle $t): array {
		$aus = [];
		foreach ($t->indexe as $i) {
			if ($i->primaer) {
				continue;
			}
			if (!$this->gleicheArt && ($i->verfahren !== '' || $i->bedingung !== '') || $i->bedingung !== '' && !Ausdruck::erlaubt($i->bedingung)) {
				$this->hinweis('index_ausgelassen', $t->name);
			} else {
				$aus[] = $i;
			}
		}
		return $aus;
	}

	abstract protected function index(Tabelle $t, Index $i, string $ort): string;

	/** Nächsten Wert der zählenden Spalte setzen */
	abstract public function zaehler(Tabelle $t, string $ort, string $name, int $naechster): void;

	/**
	 * ALTER TABLE für einen Fremdschlüssel
	 *
	 * @param string $ziel schon maskierter Name der Zieltabelle
	 */
	public function fremdschluessel(Fremdschluessel $f, string $ort, string $ziel): string {
		return 'ALTER TABLE ' . $ort . ' ADD CONSTRAINT ' . $this->db->maskiert($f->name) . ' ' . $this->verweis($f, $ziel);
	}

	protected function verweis(Fremdschluessel $f, string $ziel): string {
		return 'FOREIGN KEY (' . $this->liste($f->spalten) . ') REFERENCES ' . $ziel . ' (' . $this->liste($f->zielspalten) . ')'
			. ' ON DELETE ' . $f->beiLoeschen . ' ON UPDATE ' . $f->beiAendern;
	}

	/** @param list<string> $namen */
	protected function liste(array $namen): string {
		return implode(', ', array_map(fn (string $n): string => $this->db->maskiert($n), $namen));
	}

	protected function indexname(Index $i): string {
		$name = $i->name;
		for ($n = 2; isset($this->vergeben[strtolower($name)]); $n++) {
			$name = substr($i->name, 0, 55) . '_' . $n;
		}
		$this->vergeben[strtolower($name)] = true;
		return $this->db->maskiert($name);
	}

	protected function typ(Tabelle $t, Spalte $s): string {
		if ($this->gleicheArt) {
			if (!$this->typErlaubt($s->typ)) {
				throw new DatenbankFehler(DatenbankFehler::TYP, $t->name . '.' . $s->name);
			}
			return $s->typ;
		}
		return $this->uebersetzt($s) ?? throw new DatenbankFehler(DatenbankFehler::TYP, $t->name . '.' . $s->name);
	}

	abstract protected function typErlaubt(string $typ): bool;

	/** Typ auf dieser Datenbankart, null = gibt es hier nicht */
	abstract protected function uebersetzt(Spalte $s): ?string;

	/** DEFAULT-Teil oder leer */
	protected function vorgabe(Spalte $s): string {
		$v = $s->vorgabe;
		if ($v === null) {
			return '';
		}
		if (isset($v['jetzt'])) {
			return ' DEFAULT CURRENT_TIMESTAMP';
		}
		if (isset($v['ausdruck'])) {
			if (!$this->gleicheArt || !Ausdruck::erlaubt($v['ausdruck'])) {
				return '';
			}
			return ' DEFAULT ' . ($this->db->art === Verbindung::PGSQL ? $v['ausdruck'] : '(' . $v['ausdruck'] . ')');
		}
		$text = $v['text'] ?? '';
		if ($s->art === Spalte::WAHR && $text !== '') {
			$an = in_array(strtolower($text), ['1', 't', 'true'], true);
			return ' DEFAULT ' . ($this->db->art === Verbindung::PGSQL ? ($an ? 'true' : 'false') : ($an ? '1' : '0'));
		}
		$zahl = in_array($s->art, [Spalte::GANZ, Spalte::DEZIMAL, Spalte::GLEIT], true) && preg_match('/^-?\d+(\.\d+)?$/D', $text) === 1;
		return ' DEFAULT ' . ($zahl ? $text : $this->db->literal($text));
	}

	/** Erzeugte Spalte nur bei gleicher Datenbankart und geprüftem Ausdruck, sonst null */
	public function ausdruck(Spalte $s): ?string {
		return $this->gleicheArt && $s->erzeugt !== null && Ausdruck::erlaubt($s->erzeugt['ausdruck']) ? $s->erzeugt['ausdruck'] : null;
	}
}
