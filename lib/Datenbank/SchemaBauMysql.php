<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Tabellen für MySQL und MariaDB */
final class SchemaBauMysql extends SchemaBau {
	/** Höchstlänge eines Index in InnoDB, in Zeichen zu 4 Byte */
	private const INDEX_ZEICHEN = 768;
	/** Bis zu so vielen Zeilen entstehen die Indexe gleich mit der Tabelle; darüber ist es danach schneller */
	private const INDEXE_SOFORT = 5000;
	/** @var array<string, true> Tabellen, deren Indexe schon angelegt sind */
	private array $mitIndexen = [];
	/** @var array<string, true>|null */
	private ?array $sortierungen = null;

	#[\Override]
	public function anlegen(Tabelle $t, string $ort, int $zeilen): array {
		$teile = [];
		foreach ($t->spalten as $s) {
			$ausdruck = $this->ausdruck($s);
			$ohneVorgabe = !$this->gleicheArt && $s->breit();
			$teile[] = $this->db->maskiert($s->name) . ' ' . $this->typ($t, $s) . $this->sortierung($s->sortierung, $s->art === Spalte::TEXT)
				. ($ausdruck !== null
					? ' GENERATED ALWAYS AS (' . $ausdruck . ') ' . ($s->erzeugt['gespeichert'] ?? false ? 'STORED' : 'VIRTUAL')
					: ($s->nullErlaubt ? ' NULL' : ' NOT NULL') . ($ohneVorgabe ? '' : $this->vorgabe($s))
						. ($s->zeitBeiAenderung ? ' ON UPDATE CURRENT_TIMESTAMP' : '') . ($s->zaehlt ? ' AUTO_INCREMENT' : ''))
				. ($s->kommentar !== '' ? ' COMMENT ' . $this->db->literal($s->kommentar) : '');
		}
		$pk = $t->primaer();
		if ($pk !== null) {
			$teile[] = 'PRIMARY KEY (' . $this->indexspalten($t, $pk) . ')';
		}
		if ($zeilen <= self::INDEXE_SOFORT || $this->zaehltOhnePrimaer($t)) {
			// AUTO_INCREMENT ohne Primärschlüssel verlangt den Index sofort
			$this->mitIndexen[$t->name] = true;
			foreach ($this->brauchbar($t) as $i) {
				$teile[] = $this->index($t, $i, $ort);
			}
		}
		$maschine = in_array($t->maschine, ['MyISAM', 'Aria', 'RocksDB'], true) ? $t->maschine : 'InnoDB';
		return ['CREATE TABLE ' . $ort . ' (' . implode(', ', $teile) . ') ENGINE=' . $maschine
			. ($t->zaehlspalte() !== null && $t->naechster > 1 ? ' AUTO_INCREMENT=' . $t->naechster : '')
			. ' ROW_FORMAT=' . ($t->zeilenformat !== '' ? strtoupper($t->zeilenformat) : 'DYNAMIC')
			. ' DEFAULT CHARACTER SET utf8mb4' . $this->sortierung($t->sortierung !== '' ? $t->sortierung : 'utf8mb4_bin', true)
			. ($t->kommentar !== '' ? ' COMMENT=' . $this->db->literal($t->kommentar) : '')];
	}

	#[\Override]
	public function indexe(Tabelle $t, string $ort): array {
		if (isset($this->mitIndexen[$t->name])) {
			return [];
		}
		// Ein Befehl für alle: InnoDB liest die Tabelle dann nur einmal. Volltext geht nur einzeln.
		$gemeinsam = [];
		$aus = [];
		foreach ($this->brauchbar($t) as $i) {
			$teil = 'ADD ' . $this->index($t, $i, $ort);
			if ($i->verfahren === '') {
				$gemeinsam[] = $teil;
			} else {
				$aus[] = 'ALTER TABLE ' . $ort . ' ' . $teil;
			}
		}
		return $gemeinsam === [] ? $aus : ['ALTER TABLE ' . $ort . ' ' . implode(', ', $gemeinsam), ...$aus];
	}

	private function zaehltOhnePrimaer(Tabelle $t): bool {
		$s = $t->zaehlspalte();
		return $s !== null && ($t->primaer()?->namen()[0] ?? '') !== $s->name;
	}

	#[\Override]
	protected function index(Tabelle $t, Index $i, string $ort): string {
		return match (true) {
			$i->verfahren === 'fulltext' => 'FULLTEXT INDEX ',
			$i->verfahren === 'spatial' => 'SPATIAL INDEX ',
			$i->eindeutig => 'UNIQUE INDEX ',
			default => 'INDEX ',
		} . $this->db->maskiert($i->name) . ' (' . $this->indexspalten($t, $i) . ')';
	}

	private function indexspalten(Tabelle $t, Index $i): string {
		$frei = self::INDEX_ZEICHEN;
		$aus = [];
		foreach ($i->spalten as $s) {
			$sp = $t->spalte($s['name']);
			$laenge = $s['laenge'];
			if (!$this->gleicheArt && in_array($sp->art, [Spalte::TEXT, Spalte::BINAER, Spalte::JSON], true)) {
				$voll = $laenge > 0 ? $laenge : $sp->groesse;
				if ($voll === 0 || $voll > $frei) {
					if ($i->eindeutig) {
						throw new DatenbankFehler(DatenbankFehler::TYP, $t->name . '.' . $sp->name);
					}
					$laenge = min($frei, 191);
					$voll = $laenge;
				}
				$frei -= $voll;
			}
			$aus[] = $this->db->maskiert($sp->name) . ($laenge > 0 ? '(' . $laenge . ')' : '') . ($s['absteigend'] ? ' DESC' : '');
		}
		return implode(', ', $aus);
	}

	/** Sortierung nur, wenn dieser Server sie kennt; MySQL und MariaDB haben verschiedene */
	private function sortierung(string $name, bool $text): string {
		if ($name === '' || !$text || !$this->gleicheArt && $name !== 'utf8mb4_bin') {
			return '';
		}
		if ($this->sortierungen === null) {
			$this->sortierungen = [];
			foreach ($this->db->zeilen('SELECT collation_name AS name FROM information_schema.collations WHERE collation_name IS NOT NULL') as $z) {
				$this->sortierungen[strtolower(Feld::text($z, 'name'))] = true;
			}
		}
		$klein = strtolower($name);
		if (!isset($this->sortierungen[$klein])) {
			$klein = str_ends_with($klein, '_bin') ? 'utf8mb4_bin' : 'utf8mb4_general_ci';
		}
		return ' COLLATE ' . $klein;
	}

	#[\Override]
	public function zaehler(Tabelle $t, string $ort, string $name, int $naechster): void {
		// Sonst steht der Wert schon in CREATE TABLE
		if ($naechster > $t->naechster) {
			$this->db->ausfuehren('ALTER TABLE ' . $ort . ' AUTO_INCREMENT = ' . $naechster, [], $t->name);
		}
	}

	#[\Override]
	protected function typErlaubt(string $typ): bool {
		return preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double|bit|year|char|varchar|binary|varbinary'
			. '|tinytext|text|mediumtext|longtext|tinyblob|blob|mediumblob|longblob|json|date|datetime|timestamp|time|uuid|inet4|inet6'
			. '|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection|geomcollection|vector)'
			. '(\(\d{1,5}(,\d{1,2})?\))?( unsigned)?( zerofill)?$/D', $typ) === 1
			|| preg_match("/^(enum|set)\('(?:[^'\\\\]|'')*'(?:,'(?:[^'\\\\]|'')*')*\)$/Du", $typ) === 1;
	}

	#[\Override]
	protected function uebersetzt(Spalte $s): ?string {
		return match ($s->art) {
			Spalte::GANZ => ($s->groesse <= 16 ? 'SMALLINT' : ($s->groesse <= 32 ? 'INT' : 'BIGINT')) . ($s->ohneVorzeichen ? ' UNSIGNED' : ''),
			Spalte::WAHR => 'TINYINT(1)',
			Spalte::DEZIMAL => 'NUMERIC(' . min(65, $s->stellen[0] ?? 65) . ', ' . min(30, max(0, $s->stellen[1] ?? 30)) . ')',
			Spalte::GLEIT => 'DOUBLE PRECISION',
			// CHAR und BINARY gibt es hier nur bis 255
			Spalte::TEXT => $s->breit() ? 'LONGTEXT' : ($s->festeLaenge && $s->groesse <= 255 ? 'CHAR' : 'VARCHAR') . '(' . $s->groesse . ')',
			Spalte::BINAER => $s->breit() ? 'LONGBLOB' : ($s->festeLaenge && $s->groesse <= 255 ? 'BINARY' : 'VARBINARY') . '(' . $s->groesse . ')',
			Spalte::ZEITPUNKT => 'DATETIME(' . $s->bruchstellen() . ')',
			Spalte::DATUM => 'DATE',
			Spalte::UHRZEIT => 'TIME(' . $s->bruchstellen() . ')',
			Spalte::JSON => 'JSON',
			Spalte::FREMD => null,
		};
	}
}
