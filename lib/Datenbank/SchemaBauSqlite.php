<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Tabellen für SQLite; Fremdschlüssel gehen dort nur gleich beim Anlegen */
final class SchemaBauSqlite extends SchemaBau {
	#[\Override]
	public function anlegen(Tabelle $t, string $ort, int $zeilen): array {
		$teile = [];
		$pk = $t->primaer();
		$zaehlt = $t->zaehlspalte();
		if ($zaehlt !== null && ($pk === null || $pk->namen() !== [$zaehlt->name])) {
			// SQLite zählt nur einen einzelnen Primärschlüssel selbst weiter
			$zaehlt = null;
			$this->hinweis('zaehler_ausgelassen', $t->name);
		}
		foreach ($t->spalten as $s) {
			$ausdruck = $this->ausdruck($s);
			if ($zaehlt === $s) {
				$teile[] = $this->db->maskiert($s->name) . ' INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL';
				continue;
			}
			$teile[] = $this->db->maskiert($s->name) . ' ' . $this->typ($t, $s)
				. ($ausdruck !== null ? ' GENERATED ALWAYS AS (' . $ausdruck . ') ' . ($s->erzeugt['gespeichert'] ?? false ? 'STORED' : 'VIRTUAL') : $this->vorgabe($s))
				. ($s->nullErlaubt ? '' : ' NOT NULL')
				. ($this->gleicheArt && in_array($s->sortierung, ['NOCASE', 'RTRIM'], true) ? ' COLLATE ' . $s->sortierung : '');
		}
		if ($pk !== null && $zaehlt === null) {
			$teile[] = 'PRIMARY KEY (' . $this->liste($pk->namen()) . ')';
		}
		foreach ($t->fremdschluessel as $f) {
			$teile[] = 'CONSTRAINT ' . $this->db->maskiert($f->name) . ' ' . $this->verweis($f, $this->db->maskiert($this->db->praefix . $f->ziel));
		}
		return ['CREATE TABLE ' . $ort . ' (' . implode(', ', $teile) . ')' . ($t->ohneRowid && $pk !== null ? ' WITHOUT ROWID' : '')];
	}

	#[\Override]
	protected function index(Tabelle $t, Index $i, string $ort): string {
		$spalten = array_map(fn (array $s): string => $this->db->maskiert($s['name']) . ($s['absteigend'] ? ' DESC' : ''), $i->spalten);
		return 'CREATE ' . ($i->eindeutig ? 'UNIQUE ' : '') . 'INDEX ' . $this->indexname($i) . ' ON ' . $ort
			. ' (' . implode(', ', $spalten) . ')' . ($i->bedingung !== '' ? ' WHERE ' . $i->bedingung : '');
	}

	#[\Override]
	public function zaehler(Tabelle $t, string $ort, string $name, int $naechster): void {
		if ($t->zaehlspalte() !== null && $naechster > 1
			&& $this->db->wert("SELECT name FROM sqlite_master WHERE name = 'sqlite_sequence'") !== null) {
			$this->db->ausfuehren('DELETE FROM sqlite_sequence WHERE name = ?', [$name], $t->name);
			$this->db->ausfuehren('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$name, $naechster - 1], $t->name);
		}
	}

	#[\Override]
	protected function typErlaubt(string $typ): bool {
		return $typ === '' || preg_match('/^[A-Za-z][A-Za-z0-9 _]{0,60}(\(\s*\d+\s*(,\s*\d+\s*)?\))?( UNSIGNED)?$/Di', $typ) === 1
			&& preg_match('/\b(GENERATED|AS|DEFAULT|PRIMARY|CHECK|REFERENCES|COLLATE|NOT|NULL|UNIQUE|CONSTRAINT)\b/i', $typ) !== 1;
	}

	#[\Override]
	protected function uebersetzt(Spalte $s): ?string {
		return match ($s->art) {
			Spalte::GANZ => $s->groesse <= 16 ? 'SMALLINT' : ($s->groesse <= 32 ? 'INTEGER' : 'BIGINT'),
			Spalte::WAHR => 'BOOLEAN',
			Spalte::DEZIMAL => 'NUMERIC' . ($s->stellen !== null ? '(' . $s->stellen[0] . ', ' . $s->stellen[1] . ')' : ''),
			Spalte::GLEIT => 'DOUBLE PRECISION',
			Spalte::TEXT => $s->breit() ? 'CLOB' : ($s->festeLaenge ? 'CHAR' : 'VARCHAR') . '(' . $s->groesse . ')',
			Spalte::BINAER => 'BLOB',
			Spalte::ZEITPUNKT => 'DATETIME',
			Spalte::DATUM => 'DATE',
			Spalte::UHRZEIT => 'TIME',
			Spalte::JSON => 'CLOB',
			Spalte::FREMD => null,
		};
	}
}
