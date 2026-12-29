<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Aufbau aus MySQL oder MariaDB (information_schema) */
final class SchemaLeserMysql extends SchemaLeser {
	private bool $maria = false;

	#[\Override]
	protected function tabellen(): array {
		$this->maria = $this->db->maria();
		if (!$this->maria) {
			// MySQL 8 zeigt sonst bis zu einen Tag alte Zählerstände
			$this->db->ausfuehren('SET SESSION information_schema_stats_expiry = 0');
		}
		$hier = ' WHERE table_schema = DATABASE()';
		$spalten = $this->jeTabelle($this->db->zeilen('SELECT table_name AS tabelle, column_name AS name, data_type AS datentyp,
			column_type AS typ, is_nullable AS leer, column_default AS vorgabe, extra, character_maximum_length AS laenge,
			numeric_precision AS stellen, numeric_scale AS nachkomma, collation_name AS sortierung,
			generation_expression AS ausdruck, column_comment AS kommentar
			FROM information_schema.columns' . $hier . ' ORDER BY table_name, ordinal_position'));
		$indexe = $this->jeTabelle($this->db->zeilen('SELECT table_name AS tabelle, index_name AS name, column_name AS spalte,
			sub_part AS laenge, CASE WHEN collation = \'D\' THEN 1 ELSE 0 END AS absteigend, 1 - non_unique AS eindeutig,
			CASE WHEN index_name = \'PRIMARY\' THEN 1 ELSE 0 END AS primaer, index_type AS verfahren
			FROM information_schema.statistics' . $hier . ' ORDER BY table_name, index_name, seq_in_index'));
		$fremd = $this->jeTabelle($this->db->zeilen('SELECT k.table_name AS tabelle, k.constraint_name AS name, k.column_name AS spalte,
			k.referenced_table_name AS ziel, k.referenced_column_name AS zielspalte, r.delete_rule AS loeschen, r.update_rule AS aendern
			FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
			ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name
			WHERE k.table_schema = DATABASE() AND k.referenced_table_schema = DATABASE()
			ORDER BY k.table_name, k.constraint_name, k.ordinal_position'));
		$json = $this->pruefungen();
		foreach ($this->jeTabelle($this->db->zeilen('SELECT event_object_table AS tabelle FROM information_schema.triggers
			WHERE trigger_schema = DATABASE()')) as $t => $_) {
			$this->hinweis('ausloeser_ausgelassen', $t);
		}

		$aus = [];
		foreach ($this->jeTabelle($this->db->zeilen('SELECT table_name AS tabelle, table_type AS art, engine AS maschine,
			row_format AS zeilenformat, table_collation AS sortierung, auto_increment AS naechster, table_comment AS kommentar
			FROM information_schema.tables' . $hier)) as $t => $z) {
			$z = $z[0];
			if (Feld::text($z, 'art') !== 'BASE TABLE') {
				$this->hinweis('ansicht_ausgelassen', $t);
				continue;
			}
			$maschine = Feld::textOderNull($z, 'maschine') ?? '';
			if (!in_array($maschine, ['InnoDB', 'RocksDB'], true)) {
				$this->transaktional = false;
				$maschine = in_array($maschine, ['MyISAM', 'Aria'], true) ? $maschine : 'InnoDB';
			}
			$format = Feld::textOderNull($z, 'zeilenformat') ?? '';
			$aus[] = new Tabelle(
				$t,
				array_map(fn (array $s): Spalte => $this->spalte($s, in_array($t . '.' . Feld::text($s, 'name'), $json, true)), $spalten[$t] ?? []),
				$this->indexe($t, $indexe[$t] ?? []),
				$this->fremdschluessel($t, $fremd[$t] ?? []),
				Feld::zahlOderNull($z, 'naechster') ?? 0,
				$maschine,
				in_array($format, ['Dynamic', 'Compressed', 'Compact', 'Redundant'], true) ? $format : '',
				Feld::textOderNull($z, 'sortierung') ?? '',
				Feld::textOderNull($z, 'kommentar') ?? '',
			);
		}
		return $aus;
	}

	/** @return list<string> „tabelle.spalte“ mit JSON-Prüfung: So legt MariaDB JSON-Spalten ab */
	private function pruefungen(): array {
		$aus = [];
		try {
			$zeilen = $this->db->zeilen($this->maria
				? 'SELECT table_name AS tabelle, check_clause AS klausel FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()'
				: 'SELECT t.table_name AS tabelle, c.check_clause AS klausel FROM information_schema.check_constraints c
					JOIN information_schema.table_constraints t ON t.constraint_schema = c.constraint_schema AND t.constraint_name = c.constraint_name
					WHERE c.constraint_schema = DATABASE()');
		} catch (DatenbankFehler) {
			return [];
		}
		foreach ($this->jeTabelle($zeilen) as $t => $liste) {
			foreach ($liste as $z) {
				if (preg_match('/^json_valid\(`([^`]+)`\)$/D', Feld::text($z, 'klausel'), $m) === 1) {
					$aus[] = $t . '.' . $m[1];
				} else {
					$this->hinweis('pruefbedingung_ausgelassen', $t);
				}
			}
		}
		return $aus;
	}

	/** @param array<string, mixed> $z */
	private function spalte(array $z, bool $json): Spalte {
		$typ = strtolower(Feld::text($z, 'typ'));
		// Werte von ENUM und SET behalten ihre Schreibweise
		if (str_starts_with($typ, 'enum(') || str_starts_with($typ, 'set(')) {
			$typ = Feld::text($z, 'typ');
		}
		$dt = strtolower(Feld::text($z, 'datentyp'));
		$extra = strtolower(Feld::textOderNull($z, 'extra') ?? '');
		$laenge = Feld::textOderNull($z, 'laenge') ?? '0';
		$laenge = strlen($laenge) > 9 ? 0 : (int)$laenge;
		$bits = ['tinyint' => 16, 'smallint' => 16, 'mediumint' => 32, 'int' => 32, 'bigint' => 64, 'year' => 16];
		$art = match (true) {
			$json, $dt === 'json' => Spalte::JSON,
			$typ === 'tinyint(1)' => Spalte::WAHR,
			isset($bits[$dt]) => Spalte::GANZ,
			$dt === 'decimal' => Spalte::DEZIMAL,
			$dt === 'float', $dt === 'double' => Spalte::GLEIT,
			in_array($dt, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true) => Spalte::TEXT,
			in_array($dt, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'], true) => Spalte::BINAER,
			$dt === 'datetime', $dt === 'timestamp' => Spalte::ZEITPUNKT,
			$dt === 'date' => Spalte::DATUM,
			$dt === 'time' => Spalte::UHRZEIT,
			default => Spalte::FREMD,
		};
		$ausdruck = Feld::textOderNull($z, 'ausdruck') ?? '';
		if (!$this->maria) {
			$ausdruck = str_replace("\\'", "'", $ausdruck);
		}
		if ($ausdruck !== '' && !Ausdruck::erlaubt($ausdruck)) {
			// Die Werte sind in der Sicherung; die Spalte kommt als gewöhnliche Spalte zurück
			$this->hinweis('erzeugte_spalte_als_werte', $this->kurz(Feld::text($z, 'tabelle')) ?? '');
			$ausdruck = '';
		}
		$ohneVorzeichen = str_contains($typ, 'unsigned');
		return new Spalte(
			Feld::text($z, 'name'), $art, $json ? 'json' : $typ,
			match (true) {
				$art === Spalte::GANZ => $bits[$dt] ?? 64,
				in_array($dt, ['char', 'varchar', 'binary', 'varbinary'], true) => $laenge,
				default => 0,
			},
			$art === Spalte::DEZIMAL ? [Feld::zahl($z, 'stellen'), Feld::zahl($z, 'nachkomma')] : null,
			$ohneVorzeichen,
			$dt === 'char' || $dt === 'binary',
			Feld::text($z, 'leer') === 'YES',
			$ausdruck === '' ? $this->vorgabe($z, str_contains($extra, 'default_generated')) : null,
			str_contains($extra, 'auto_increment'),
			$ausdruck === '' ? null : ['ausdruck' => $ausdruck, 'gespeichert' => str_contains($extra, 'stored') || str_contains($extra, 'persistent')],
			$art === Spalte::TEXT || $art === Spalte::FREMD ? Feld::textOderNull($z, 'sortierung') ?? '' : '',
			Feld::textOderNull($z, 'kommentar') ?? '',
			str_contains($extra, 'on update current_timestamp'),
		);
	}

	/**
	 * @param array<string, mixed> $z
	 * @return array{text?: string, jetzt?: true, ausdruck?: string}|null
	 */
	private function vorgabe(array $z, bool $berechnet): ?array {
		$v = Feld::textOderNull($z, 'vorgabe');
		if ($v === null || ($this->maria && strtoupper($v) === 'NULL')) {
			return null;
		}
		if (preg_match('/^current_timestamp(\(\d?\))?$/Di', $v) === 1) {
			return ['jetzt' => true];
		}
		if ($this->maria) {
			$text = self::ausLiteral($v);
			if ($text !== null) {
				return ['text' => str_replace('\\\\', '\\', $text)];
			}
			if (preg_match('/^-?\d+(\.\d+)?$/D', $v) === 1) {
				return ['text' => $v];
			}
			return Ausdruck::erlaubt($v) ? ['ausdruck' => $v] : null;
		}
		if ($berechnet) {
			return Ausdruck::erlaubt($v) ? ['ausdruck' => $v] : null;
		}
		return ['text' => $v];
	}
}
