<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Aufbau aus PostgreSQL (pg_catalog, aktuelles Schema der Verbindung) */
final class SchemaLeserPgsql extends SchemaLeser {
	private const VON = ' FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema() ';

	#[\Override]
	protected function tabellen(): array {
		$spalten = $this->jeTabelle($this->db->zeilen('SELECT c.relname AS tabelle, a.attname AS name,
			format_type(a.atttypid, a.atttypmod) AS typ, a.attnotnull AS pflicht, a.attidentity::text AS ident,
			a.attgenerated::text AS erzeugt, pg_get_expr(d.adbin, d.adrelid) AS vorgabe, co.collname AS sortierung,
			col_description(c.oid, a.attnum) AS kommentar,
			(SELECT sn.nspname || chr(10) || s.relname FROM pg_depend dep JOIN pg_class s ON s.relkind = \'S\'
				AND ((dep.classid = \'pg_attrdef\'::regclass AND dep.objid = d.oid AND s.oid = dep.refobjid)
				OR (dep.classid = \'pg_class\'::regclass AND dep.deptype = \'i\' AND dep.objid = s.oid
					AND dep.refobjid = c.oid AND dep.refobjsubid = a.attnum))
				JOIN pg_namespace sn ON sn.oid = s.relnamespace LIMIT 1) AS folge
			' . self::VON . 'JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
			LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
			LEFT JOIN pg_collation co ON co.oid = a.attcollation AND co.collname <> \'default\'
			WHERE c.relkind IN (\'r\', \'p\') ORDER BY c.relname, a.attnum'));
		$indexe = $this->jeTabelle($this->db->zeilen('SELECT c.relname AS tabelle, ic.relname AS name, a.attname AS spalte,
			i.indoption[k.nr - 1] & 1 AS absteigend, i.indisunique AS eindeutig, i.indisprimary AS primaer, am.amname AS verfahren,
			pg_get_expr(i.indpred, i.indrelid) AS bedingung, CASE WHEN o.opcdefault THEN NULL ELSE o.opcname END AS klasse
			' . self::VON . 'JOIN pg_index i ON i.indrelid = c.oid JOIN pg_class ic ON ic.oid = i.indexrelid JOIN pg_am am ON am.oid = ic.relam
			CROSS JOIN LATERAL generate_series(1, i.indnkeyatts::int) AS k(nr)
			LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = i.indkey[k.nr - 1] AND a.attnum > 0
			LEFT JOIN pg_opclass o ON o.oid = i.indclass[k.nr - 1]
			WHERE c.relkind IN (\'r\', \'p\') ORDER BY c.relname, ic.relname, k.nr'));
		$aktion = 'CASE %s WHEN \'a\' THEN \'NO ACTION\' WHEN \'r\' THEN \'RESTRICT\' WHEN \'c\' THEN \'CASCADE\'
			WHEN \'n\' THEN \'SET NULL\' ELSE \'SET DEFAULT\' END';
		$fremd = $this->jeTabelle($this->db->zeilen('SELECT c.relname AS tabelle, co.conname AS name, a.attname AS spalte,
			z.relname AS ziel, za.attname AS zielspalte, ' . sprintf($aktion, 'co.confdeltype') . ' AS loeschen,
			' . sprintf($aktion, 'co.confupdtype') . ' AS aendern ' . self::VON . 'JOIN pg_constraint co ON co.conrelid = c.oid AND co.contype = \'f\'
			JOIN pg_class z ON z.oid = co.confrelid CROSS JOIN LATERAL generate_subscripts(co.conkey, 1) AS k(nr)
			JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = co.conkey[k.nr]
			JOIN pg_attribute za ON za.attrelid = z.oid AND za.attnum = co.confkey[k.nr]
			ORDER BY c.relname, co.conname, k.nr'));
		foreach (['pruefbedingung_ausgelassen' => 'JOIN pg_constraint co ON co.conrelid = c.oid AND co.contype IN (\'c\', \'x\')',
			'ausloeser_ausgelassen' => 'JOIN pg_trigger t ON t.tgrelid = c.oid AND NOT t.tgisinternal',
			'ansicht_ausgelassen' => 'WHERE c.relkind IN (\'v\', \'m\', \'f\')',
			'aufteilung_ausgelassen' => 'WHERE c.relkind = \'p\''] as $art => $dazu) {
			foreach ($this->jeTabelle($this->db->zeilen('SELECT DISTINCT c.relname AS tabelle' . self::VON . $dazu)) as $t => $_) {
				$this->hinweis($art, $t);
			}
		}

		$aus = [];
		foreach ($this->jeTabelle($this->db->zeilen('SELECT c.relname AS tabelle, obj_description(c.oid, \'pg_class\') AS kommentar'
			. self::VON . 'WHERE c.relkind IN (\'r\', \'p\') AND NOT c.relispartition')) as $t => $z) {
			$naechster = 0;
			foreach ($spalten[$t] ?? [] as $s) {
				$folge = Feld::textOderNull($s, 'folge');
				if ($folge !== null && $naechster === 0) {
					[$schema, $name] = explode("\n", $folge . "\n");
					$f = $this->db->zeilen('SELECT last_value AS stand, is_called AS benutzt FROM '
						. $this->db->maskiert($schema) . '.' . $this->db->maskiert($name))[0] ?? [];
					$naechster = Feld::zahl($f, 'stand') + (Feld::wahr($f, 'benutzt') ? 1 : 0);
				}
			}
			$aus[] = new Tabelle($t, array_map(fn (array $s): Spalte => $this->spalte($t, $s), $spalten[$t] ?? []),
				$this->indexe($t, $indexe[$t] ?? []), $this->fremdschluessel($t, $fremd[$t] ?? []), $naechster,
				kommentar: Feld::textOderNull($z[0], 'kommentar') ?? '');
		}
		return $aus;
	}

	/** @param array<string, mixed> $z */
	private function spalte(string $tabelle, array $z): Spalte {
		$typ = Feld::text($z, 'typ');
		preg_match('/^([a-z ]+?)(?:\((\d+)(?:,(-?\d+))?\))?( with(?:out)? time zone)?$/D', $typ, $m);
		$grund = trim($m[1] ?? '');
		$n = (int)($m[2] ?? 0);
		$art = match ($grund) {
			'smallint', 'integer', 'bigint' => Spalte::GANZ,
			'boolean' => Spalte::WAHR,
			'numeric' => Spalte::DEZIMAL,
			'real', 'double precision' => Spalte::GLEIT,
			'text', 'character varying', 'character' => Spalte::TEXT,
			'bytea' => Spalte::BINAER,
			'timestamp' => Spalte::ZEITPUNKT,
			'date' => Spalte::DATUM,
			'time' => Spalte::UHRZEIT,
			'json', 'jsonb' => Spalte::JSON,
			default => Spalte::FREMD,
		};
		$erzeugt = null;
		$v = Feld::textOderNull($z, 'vorgabe');
		if (Feld::textOderNull($z, 'erzeugt') === 's') {
			if ($v !== null && Ausdruck::erlaubt($v)) {
				$erzeugt = ['ausdruck' => $v, 'gespeichert' => true];
			} else {
				$this->hinweis('erzeugte_spalte_als_werte', $tabelle);
			}
			$v = null;
		}
		$zaehlt = isset($z['folge']);
		return new Spalte(
			Feld::text($z, 'name'), $art, $typ,
			match (true) {
				$art === Spalte::GANZ => ['smallint' => 16, 'integer' => 32, 'bigint' => 64][$grund] ?? 64,
				$art === Spalte::TEXT => $n,
				default => 0,
			},
			$art === Spalte::DEZIMAL && $n > 0 ? [$n, (int)($m[3] ?? 0)] : null,
			false, $grund === 'character', !Feld::wahr($z, 'pflicht'), $zaehlt || $v === null ? null : self::vorgabe($v), $zaehlt, $erzeugt,
			Feld::textOderNull($z, 'sortierung') ?? '', Feld::textOderNull($z, 'kommentar') ?? '',
		);
	}

	/** @return array{text?: string, jetzt?: true, ausdruck?: string}|null */
	private static function vorgabe(string $v): ?array {
		$ohne = preg_replace('/::[a-z][a-z ]*(\(\d+(,\d+)?\))?(\[\])?$/D', '', $v) ?? $v;
		if (preg_match('/^NULL$/Di', $ohne) === 1) {
			return null;
		}
		if (preg_match('/^(now\(\)|CURRENT_TIMESTAMP)$/Di', $ohne) === 1) {
			return ['jetzt' => true];
		}
		$text = self::ausLiteral($ohne);
		if ($text !== null) {
			return ['text' => $text];
		}
		if (preg_match('/^\(?(-?\d+(?:\.\d+)?)\)?$/D', $ohne, $m) === 1) {
			return ['text' => $m[1]];
		}
		if ($ohne === 'true' || $ohne === 'false') {
			return ['text' => $ohne];
		}
		return Ausdruck::erlaubt($v) ? ['ausdruck' => $v] : null;
	}
}
