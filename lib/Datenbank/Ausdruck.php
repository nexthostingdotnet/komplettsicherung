<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Prüft SQL-Ausdrücke aus einer Sicherung (erzeugte Spalten, Vorgabewerte, Teilindexe), bevor sie wieder in ein
 * CREATE TABLE kommen. Erlaubt sind nur Namen, Zahlen, Texte, Rechenzeichen, Klammern und eine feste Liste einfacher
 * Funktionen ohne Nebenwirkung. Alles andere wird nicht übernommen.
 */
final class Ausdruck {
	private const FUNKTIONEN = ['abs', 'ceil', 'ceiling', 'char_length', 'coalesce', 'concat', 'concat_ws', 'date', 'date_trunc',
		'floor', 'greatest', 'hex', 'if', 'ifnull', 'in', 'instr', 'json_extract', 'json_unquote', 'json_valid', 'json_value',
		'least', 'left', 'length', 'lower', 'ltrim', 'md5', 'mod', 'month', 'nullif', 'octet_length', 'replace', 'right', 'round',
		'rtrim', 'sha1', 'sha2', 'strftime', 'strpos', 'substr', 'substring', 'to_tsvector', 'trim', 'unhex', 'unix_timestamp',
		'upper', 'year', 'uuid', 'gen_random_uuid', 'now', 'current_timestamp', 'cast', 'convert', 'and', 'or', 'not', 'when',
		'then', 'else', 'is', 'decimal', 'numeric', 'varchar', 'char', 'character', 'varying', 'signed', 'unsigned', 'timestamp',
		'curdate', 'any', 'array'];
	private const VERBOTEN = ['select', 'insert', 'update', 'delete', 'drop', 'create', 'alter', 'into', 'from', 'union', 'copy',
		'call', 'exec', 'execute', 'set', 'grant', 'load', 'attach', 'pragma', 'returning', 'with'];

	public static function erlaubt(string $sql): bool {
		if ($sql === '' || strlen($sql) > 4000 || preg_match('/[\x00-\x08\x0b-\x1f\x7f\\\\;#]|--|\/\*/', $sql) === 1) {
			return false;
		}
		$n = preg_match_all('/\s+|\'(?:[^\']|\'\')*\'|"[^"]+"|`[^`]+`|[A-Za-z_][A-Za-z0-9_]*|\d+(?:\.\d+)?|::|\|\||->>?|<=>|[<>!]=|<>|[-+*\/%=<>~&|^(),.\[\]]/',
			$sql, $treffer);
		if ($n === false || implode('', $treffer[0]) !== $sql) {
			return false;
		}
		$tiefe = 0;
		$teile = array_values(array_filter($treffer[0], static fn (string $t): bool => trim($t) !== ''));
		$vorher = '';
		foreach ($teile as $t) {
			$davor = $vorher;
			$vorher = strtolower($t);
			if ($t === '(' || $t === '[') {
				$tiefe++;
				if ($t === '(' && preg_match('/^([a-z_]|["`])/', $davor) === 1 && !in_array($davor, self::FUNKTIONEN, true)) {
					return false;
				}
			} elseif ($t === ')' || $t === ']') {
				if (--$tiefe < 0) {
					return false;
				}
			} elseif (in_array(strtolower($t), self::VERBOTEN, true)) {
				return false;
			}
		}
		return $tiefe === 0;
	}
}
