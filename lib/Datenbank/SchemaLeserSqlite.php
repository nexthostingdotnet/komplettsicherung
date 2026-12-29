<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Aufbau aus SQLite (PRAGMA; Sortierung und erzeugte Spalten stehen nur im CREATE TABLE) */
final class SchemaLeserSqlite extends SchemaLeser {
	#[\Override]
	protected function tabellen(): array {
		$zaehler = [];
		if ($this->db->wert("SELECT name FROM sqlite_master WHERE name = 'sqlite_sequence'") !== null) {
			foreach ($this->db->zeilen('SELECT name, seq FROM sqlite_sequence') as $z) {
				$zaehler[Feld::text($z, 'name')] = Feld::zahlOderNull($z, 'seq') ?? 0;
			}
		}
		$aus = [];
		foreach ($this->db->zeilen("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE type IN ('table', 'view', 'trigger')
			AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'") as $z) {
			$voll = Feld::text($z, 'name');
			$t = $this->kurz(Feld::text($z, 'tbl_name'));
			if ($t === null) {
				continue;
			}
			$sql = Feld::textOderNull($z, 'sql') ?? '';
			$art = Feld::text($z, 'type');
			if ($art !== 'table' || preg_match('/^\s*CREATE\s+VIRTUAL/i', $sql) === 1) {
				$this->hinweis($art === 'trigger' ? 'ausloeser_ausgelassen' : 'ansicht_ausgelassen', $t);
				continue;
			}
			$aus[] = $this->tabelle($t, $voll, $sql, $zaehler[$voll] ?? 0);
		}
		return $aus;
	}

	private function tabelle(string $t, string $voll, string $sql, int $letzter): Tabelle {
		$m = $this->db->maskiert($voll);
		$zeilen = $this->db->zeilen('PRAGMA table_xinfo(' . $m . ')');
		[$teile, $ende] = self::zerlegen($sql);
		$pk = [];
		foreach ($zeilen as $z) {
			if (Feld::zahl($z, 'pk') > 0) {
				$pk[Feld::zahl($z, 'pk')] = Feld::text($z, 'name');
			}
		}
		ksort($pk);
		$selbst = preg_match('/\bAUTOINCREMENT\b/i', $sql) === 1;
		$spalten = [];
		foreach ($zeilen as $z) {
			$name = Feld::text($z, 'name');
			$rest = $teile[mb_strtolower($name, 'UTF-8')] ?? '';
			// INTEGER PRIMARY KEY ist die Zeilennummer selbst, nie NULL und zählt von allein
			$rowid = count($pk) === 1 && in_array($name, $pk, true) && strtoupper(Feld::text($z, 'type')) === 'INTEGER';
			$spalten[] = $this->spalte($t, $z, $rest, $rowid, $rowid && $selbst);
		}
		if (stripos($sql, 'CHECK') !== false && preg_match('/\bCHECK\s*\(/i', $sql) === 1) {
			$this->hinweis('pruefbedingung_ausgelassen', $t);
		}
		$indexe = [];
		foreach ($this->db->zeilen('PRAGMA index_list(' . $m . ')') as $i) {
			$name = Feld::text($i, 'name');
			$herkunft = Feld::text($i, 'origin');
			if ($herkunft === 'pk') {
				continue;
			}
			$bedingung = '';
			if (Feld::wahr($i, 'partial')) {
				$is = $this->db->wert("SELECT sql FROM sqlite_master WHERE type = 'index' AND name = ?", [$name]) ?? '';
				$bedingung = preg_match('/\)\s*WHERE\s+(.+)$/Dis', $is, $w) === 1 ? trim($w[1]) : 'unlesbar(';
			}
			$neu = $herkunft === 'u' ? substr($voll, 0, 50) . '_u' . count($indexe) : $name;
			foreach ($this->db->zeilen('PRAGMA index_xinfo(' . $this->db->maskiert($name) . ')') as $s) {
				if (Feld::wahr($s, 'key')) {
					$indexe[] = ['name' => $neu, 'spalte' => $s['name'],
						'absteigend' => $s['desc'], 'eindeutig' => $i['unique'], 'bedingung' => $bedingung];
				}
			}
		}
		$liste = $this->indexe($t, $indexe);
		if ($pk !== []) {
			array_unshift($liste, new Index('primary', array_map(
				static fn (string $n): array => ['name' => $n, 'laenge' => 0, 'absteigend' => false, 'klasse' => ''], array_values($pk)), true, true));
		}
		$fremd = [];
		foreach ($this->db->zeilen('PRAGMA foreign_key_list(' . $m . ')') as $f) {
			$ziel = Feld::text($f, 'table');
			$fremd[] = ['name' => substr('fk_' . $t, 0, 50) . '_' . Feld::text($f, 'id'), 'spalte' => $f['from'], 'ziel' => $ziel,
				'zielspalte' => $f['to'] ?? $this->db->wert('SELECT name FROM pragma_table_info(?) WHERE pk = ?', [$ziel, Feld::zahl($f, 'seq') + 1]),
				'loeschen' => $f['on_delete'], 'aendern' => $f['on_update']];
		}
		return new Tabelle($t, $spalten, $liste, $this->fremdschluessel($t, $fremd), $selbst ? $letzter + 1 : 0,
			ohneRowid: preg_match('/\bWITHOUT\s+ROWID\b/i', $ende) === 1);
	}

	/** @param array<string, mixed> $z */
	private function spalte(string $t, array $z, string $rest, bool $rowid, bool $zaehlt): Spalte {
		$typ = trim(Feld::text($z, 'type'));
		$verborgen = Feld::zahl($z, 'hidden');
		// SQLite hängt GENERATED ALWAYS an den Typnamen
		$typ = trim(preg_replace('/\s*GENERATED\s+ALWAYS\s*$/Di', '', $typ) ?? $typ);
		$klein = strtolower($typ);
		preg_match('/\((\d+)(?:\s*,\s*(\d+))?\)/', $typ, $m);
		$n = (int)($m[1] ?? 0);
		$art = match (true) {
			str_contains($klein, 'bool') => Spalte::WAHR,
			str_contains($klein, 'int') && !str_contains($klein, 'point') => Spalte::GANZ,
			str_contains($klein, 'char') => Spalte::TEXT,
			str_contains($klein, 'clob'), str_contains($klein, 'text') => Spalte::TEXT,
			str_contains($klein, 'blob'), str_contains($klein, 'binary') => Spalte::BINAER,
			str_contains($klein, 'datetime'), str_contains($klein, 'timestamp') => Spalte::ZEITPUNKT,
			str_contains($klein, 'date') => Spalte::DATUM,
			str_contains($klein, 'time') => Spalte::UHRZEIT,
			str_contains($klein, 'numeric'), str_contains($klein, 'decimal') => Spalte::DEZIMAL,
			str_contains($klein, 'real'), str_contains($klein, 'double'), str_contains($klein, 'float') => Spalte::GLEIT,
			str_contains($klein, 'json') => Spalte::JSON,
			default => Spalte::FREMD,
		};
		$erzeugt = null;
		if ($verborgen === 2 || $verborgen === 3) {
			$ausdruck = self::klammer($rest, '/\bAS\s*\(/i');
			if ($ausdruck !== '' && Ausdruck::erlaubt($ausdruck)) {
				$erzeugt = ['ausdruck' => $ausdruck, 'gespeichert' => $verborgen === 3];
			} else {
				$this->hinweis('erzeugte_spalte_als_werte', $t);
			}
		}
		return new Spalte(
			Feld::text($z, 'name'), $art, $typ,
			match (true) {
				$art === Spalte::GANZ => match (true) {
					$rowid, str_contains($klein, 'big') => 64,
					str_contains($klein, 'small') => 16,
					default => 32,
				},
				$art === Spalte::TEXT && str_contains($klein, 'char') => $n,
				default => 0,
			},
			$art === Spalte::DEZIMAL && $n > 0 ? [$n, (int)($m[2] ?? 0)] : null,
			str_contains($klein, 'unsigned'), false, !$rowid && !Feld::wahr($z, 'notnull'), $this->vorgabe(Feld::textOderNull($z, 'dflt_value')),
			$zaehlt, $erzeugt, preg_match('/\bCOLLATE\s+"?(NOCASE|RTRIM)\b/i', $rest, $c) === 1 ? strtoupper($c[1]) : '',
		);
	}

	/** @return array{text?: string, jetzt?: true, ausdruck?: string}|null */
	private function vorgabe(?string $v): ?array {
		if ($v === null || strtoupper($v) === 'NULL') {
			return null;
		}
		if (strtoupper($v) === 'CURRENT_TIMESTAMP') {
			return ['jetzt' => true];
		}
		$text = self::ausLiteral($v) ?? (preg_match('/^"([^"]*)"$/D', $v, $m) === 1 ? $m[1] : null);
		if ($text !== null || preg_match('/^[-+]?\d+(\.\d+)?$|^(true|false)$/Di', $v) === 1) {
			return ['text' => $text ?? $v];
		}
		return Ausdruck::erlaubt($v) ? ['ausdruck' => $v] : null;
	}

	/**
	 * CREATE TABLE in die Teile der einzelnen Spalten zerlegen: Kommas in Klammern und Texten zählen nicht
	 *
	 * @return array{array<string, string>, string} Spaltenname klein => Rest der Zeile; Text nach der schließenden Klammer
	 */
	private static function zerlegen(string $sql): array {
		$an = strpos($sql, '(');
		if ($an === false) {
			return [[], ''];
		}
		preg_match_all('/\'(?:[^\']|\'\')*\'|"[^"]*"|`[^`]*`|\[[^\]]*\]|--[^\n]*|\/\*.*?\*\/|[(),]|[^\'"`\[(),\/-]+|[\/\[-]/s', substr($sql, $an + 1), $t);
		$tiefe = 0;
		$teile = [''];
		$ende = null;
		foreach ($t[0] as $s) {
			if ($ende !== null) {
				$ende .= $s;
			} elseif (str_starts_with($s, '--') || str_starts_with($s, '/*')) {
				continue;
			} elseif ($s === ')' && $tiefe === 0) {
				$ende = '';
			} elseif ($s === ',' && $tiefe === 0) {
				$teile[] = '';
			} else {
				$tiefe += $s === '(' ? 1 : ($s === ')' ? -1 : 0);
				$teile[count($teile) - 1] .= $s;
			}
		}
		$aus = [];
		foreach ($teile as $teil) {
			if (preg_match('/^\s*(?:"([^"]+)"|`([^`]+)`|\[([^\]]+)\]|(\w+))(.*)$/Dsu', $teil, $m) === 1) {
				$aus[mb_strtolower($m[1] . $m[2] . $m[3] . $m[4], 'UTF-8')] ??= $m[5];
			}
		}
		return [$aus, $ende ?? ''];
	}

	/**
	 * Inhalt der Klammer nach der ersten Fundstelle von $muster, das mit der Klammer enden muss
	 *
	 * @param non-empty-string $muster
	 */
	private static function klammer(string $text, string $muster): string {
		if (preg_match($muster, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
			return '';
		}
		$ab = $m[0][1] + strlen($m[0][0]);
		$tiefe = 1;
		for ($i = $ab, $n = strlen($text); $i < $n; $i++) {
			if ($text[$i] === "'") {
				$bis = strpos($text, "'", $i + 1);
				$i = $bis === false ? $n : $bis;
			} elseif ($text[$i] === '(') {
				$tiefe++;
			} elseif ($text[$i] === ')' && --$tiefe === 0) {
				return trim(substr($text, $ab, $i - $ab));
			}
		}
		return '';
	}
}
