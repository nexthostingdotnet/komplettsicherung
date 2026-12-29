<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Tabellen für PostgreSQL */
final class SchemaBauPgsql extends SchemaBau {
	#[\Override]
	public function anlegen(Tabelle $t, string $ort, int $zeilen): array {
		$teile = [];
		$danach = [];
		foreach ($t->spalten as $s) {
			$ausdruck = $this->ausdruck($s);
			$typ = $this->typ($t, $s);
			if ($s->zaehlt) {
				$typ = $s->groesse <= 16 ? 'SMALLSERIAL' : ($s->groesse <= 32 ? 'SERIAL' : 'BIGSERIAL');
			}
			$sort = $this->gleicheArt && $s->sortierung !== '' && $this->db->wert('SELECT 1 FROM pg_collation WHERE collname = ? LIMIT 1',
				[$s->sortierung]) !== null ? ' COLLATE ' . $this->db->maskiert($s->sortierung) : '';
			$teile[] = $this->db->maskiert($s->name) . ' ' . $typ . $sort
				. ($ausdruck !== null ? ' GENERATED ALWAYS AS (' . $ausdruck . ') STORED' : $this->vorgabe($s))
				. ($s->nullErlaubt ? '' : ' NOT NULL');
			if ($this->gleicheArt && $s->kommentar !== '') {
				$danach[] = 'COMMENT ON COLUMN ' . $ort . '.' . $this->db->maskiert($s->name) . ' IS ' . $this->db->literal($s->kommentar);
			}
		}
		$pk = $t->primaer();
		if ($pk !== null) {
			$name = $this->gleicheArt ? 'CONSTRAINT ' . $this->indexname($pk) . ' ' : '';
			$teile[] = $name . 'PRIMARY KEY (' . $this->liste($pk->namen()) . ')';
		}
		if ($t->kommentar !== '') {
			$danach[] = 'COMMENT ON TABLE ' . $ort . ' IS ' . $this->db->literal($t->kommentar);
		}
		return ['CREATE TABLE ' . $ort . ' (' . implode(', ', $teile) . ')', ...$danach];
	}

	#[\Override]
	protected function index(Tabelle $t, Index $i, string $ort): string {
		$spalten = array_map(fn (array $s): string => $this->db->maskiert($s['name'])
			. ($s['klasse'] !== '' && $this->gleicheArt ? ' ' . $s['klasse'] : '') . ($s['absteigend'] ? ' DESC' : ''), $i->spalten);
		return 'CREATE ' . ($i->eindeutig ? 'UNIQUE ' : '') . 'INDEX ' . $this->indexname($i) . ' ON ' . $ort
			. ($i->verfahren !== '' ? ' USING ' . $i->verfahren : '') . ' (' . implode(', ', $spalten) . ')'
			. ($i->bedingung !== '' ? ' WHERE ' . $i->bedingung : '');
	}

	#[\Override]
	public function zaehler(Tabelle $t, string $ort, string $name, int $naechster): void {
		$s = $t->zaehlspalte();
		if ($s !== null && $naechster > 0) {
			$this->db->ausfuehren('SELECT setval(pg_get_serial_sequence(?, ?)::regclass, ?::bigint, false)', [$ort, $s->name, $naechster], $t->name);
		}
	}

	#[\Override]
	protected function typErlaubt(string $typ): bool {
		return preg_match('/^(double precision|character varying|bit varying|[a-z_][a-z0-9_]{0,62})(\(\d+(,-?\d+)?\))?( with(out)? time zone)?(\[\])*$/D', $typ) === 1;
	}

	#[\Override]
	protected function uebersetzt(Spalte $s): ?string {
		return match ($s->art) {
			// Werte ohne Vorzeichen brauchen den nächstgrößeren Typ
			Spalte::GANZ => match (true) {
				$s->groesse <= 16 && !$s->ohneVorzeichen => 'SMALLINT',
				$s->groesse <= 32 && !$s->ohneVorzeichen, $s->groesse <= 16 => 'INT',
				default => 'BIGINT',
			},
			Spalte::WAHR => 'BOOLEAN',
			Spalte::DEZIMAL => 'NUMERIC' . ($s->stellen !== null ? '(' . $s->stellen[0] . ', ' . $s->stellen[1] . ')' : ''),
			Spalte::GLEIT => 'DOUBLE PRECISION',
			Spalte::TEXT => $s->breit() ? 'TEXT' : ($s->festeLaenge ? 'CHAR' : 'VARCHAR') . '(' . $s->groesse . ')',
			Spalte::BINAER => 'BYTEA',
			Spalte::ZEITPUNKT => 'TIMESTAMP(' . $s->bruchstellen() . ') ' . (str_ends_with($s->typ, ' with time zone') ? 'WITH' : 'WITHOUT') . ' TIME ZONE',
			Spalte::DATUM => 'DATE',
			Spalte::UHRZEIT => 'TIME(' . $s->bruchstellen() . ') WITHOUT TIME ZONE',
			Spalte::JSON => $s->typ === 'jsonb' ? 'JSONB' : 'JSON',
			Spalte::FREMD => null,
		};
	}
}
