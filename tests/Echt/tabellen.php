<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Tabellen, wie andere Apps oder Hand sie anlegen: ohne Primärschlüssel, mit zusammengesetztem Schlüssel, erzeugten
 * Spalten, großen Inhalten, Fremdschlüsseln, Reservewörtern und Typen, die Nextcloud nicht nutzt.
 */
return static function (string $art, string $p): array {
	$my = $art === 'mysql';
	$pg = $art === 'pgsql';
	$q = static fn (string $n): string => $my ? "`$n`" : "\"$n\"";
	$ende = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
	$zahl = $my ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : ($pg ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');
	$binaer = $my ? 'LONGBLOB' : ($pg ? 'BYTEA' : 'BLOB');
	$zeit = $my ? 'DATETIME(6)' : ($pg ? 'TIMESTAMP(6)' : 'DATETIME');
	$aus = [];
	foreach (['kind', 'eltern', 'lob', 'ohne', 'zusammen', 'erzeugt', 'typen', 'leer', 'eigen'] as $t) {
		$aus[] = "DROP TABLE IF EXISTS {$p}fremd_$t" . ($pg ? ' CASCADE' : '');
	}
	$aus[] = "CREATE TABLE {$p}fremd_lob (id INT NOT NULL PRIMARY KEY, daten $binaer NOT NULL, notiz VARCHAR(200) NOT NULL)$ende";
	$aus[] = "CREATE TABLE {$p}fremd_ohne (a INT, b VARCHAR(100))$ende";
	$aus[] = "INSERT INTO {$p}fremd_ohne (a, b) VALUES (1, 'doppelt'), (1, 'doppelt'), (NULL, NULL), (2, '')";
	$aus[] = "CREATE TABLE {$p}fremd_zusammen (gruppe VARCHAR(50) NOT NULL, " . $q('order') . ' INT NOT NULL, wert DECIMAL(20,6), PRIMARY KEY (gruppe, '
		. $q('order') . "))$ende";
	$werte = [];
	for ($i = 0; $i < 300; $i++) {
		$werte[] = "('" . ['Ä', 'a', 'A', 'ß', '😀', 'z z'][$i % 6] . "', $i, " . ($i / 8) . ')';
	}
	$aus[] = "INSERT INTO {$p}fremd_zusammen (gruppe, " . $q('order') . ', wert) VALUES ' . implode(', ', $werte);
	$aus[] = "CREATE TABLE {$p}fremd_erzeugt (id $zahl, netto INT NOT NULL, brutto INT GENERATED ALWAYS AS (netto * 119 / 100) STORED)$ende";
	$aus[] = "INSERT INTO {$p}fremd_erzeugt (netto) VALUES (100), (200), (333)";
	$aus[] = "DELETE FROM {$p}fremd_erzeugt WHERE netto = 333";
	$aus[] = "CREATE TABLE {$p}fremd_eltern (id $zahl, name VARCHAR(64) NOT NULL DEFAULT 'O''Brien \\\\ x')$ende";
	$aus[] = "INSERT INTO {$p}fremd_eltern (name) VALUES ('eins'), ('zwei')";
	$aus[] = "CREATE TABLE {$p}fremd_kind (id $zahl, eltern BIGINT NOT NULL, CONSTRAINT fremd_fk FOREIGN KEY (eltern) REFERENCES {$p}fremd_eltern (id) ON DELETE CASCADE)$ende";
	$aus[] = "INSERT INTO {$p}fremd_kind (eltern) VALUES (1), (2), (2)";
	$aus[] = "CREATE TABLE {$p}fremd_leer (id $zahl)$ende";
	$gleit = $my ? 'DOUBLE' : 'DOUBLE PRECISION';
	$aus[] = "CREATE TABLE {$p}fremd_typen (id INT NOT NULL PRIMARY KEY, g $gleit, f " . ($pg ? 'REAL' : 'FLOAT') . ", z $zeit DEFAULT CURRENT_TIMESTAMP, d DATE, u TIME, j "
		. ($pg ? 'JSONB' : ($my ? 'JSON' : 'TEXT')) . ", w BOOLEAN, gross BIGINT, dez NUMERIC(30,10))$ende";
	$aus[] = "INSERT INTO {$p}fremd_typen VALUES (1, 0.1, 0.1, '2026-03-29 02:30:00.123456', '2024-02-29', '23:59:59', '{\"b\": 1, \"a\": [1, 2.5, \"ü\"]}', "
		. ($pg ? 'true' : '1') . ', 9223372036854775807, 12345678901234567890.0123456789)';
	$aus[] = "INSERT INTO {$p}fremd_typen VALUES (2, -1.7976931348623157e308, 3.4e38, NULL, NULL, NULL, NULL, NULL, -9223372036854775807, -0.0000000001)";
	$aus[] = "INSERT INTO {$p}fremd_typen (id, g) VALUES (3, 5e-324)";
	if ($my) {
		$aus[] = "CREATE TABLE {$p}fremd_eigen (id BINARY(16) NOT NULL PRIMARY KEY, e ENUM('ja','nein','viel''leicht') NOT NULL, s SET('a','b'), bi BIT(12), jahr YEAR,
			t TIMESTAMP(3) NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3), txt MEDIUMTEXT CHARACTER SET latin1, u INT UNSIGNED, KEY kurz (txt(20))) ENGINE=InnoDB";
		$aus[] = "INSERT INTO {$p}fremd_eigen VALUES (UNHEX('00FF10203040506070808090A0B0C0D0'), 'viel''leicht', 'a,b', b'101000000001', 2026, '2026-10-25 01:30:00.123', 'Grüße', 4294967295)";
	} elseif ($pg) {
		$aus[] = "CREATE TABLE {$p}fremd_eigen (id UUID NOT NULL PRIMARY KEY, netz INET, liste INTEGER[], text_liste TEXT[], zone TIMESTAMPTZ, dauer INTERVAL, suche TSVECTOR, c CHAR(5))";
		$aus[] = "INSERT INTO {$p}fremd_eigen VALUES ('00ff1020-3040-5060-7080-8090a0b0c0d0', '10.0.0.0/8', '{1,NULL,3}', '{\"a,b\",\"ü\"}', '2026-10-25 01:30:00.5+02', '1 mon 2 days 03:04:05', 'a:1 b:2', 'ab')";
		$aus[] = "CREATE INDEX {$p}fremd_eigen_gin ON {$p}fremd_eigen USING gin (suche)";
		$aus[] = "CREATE UNIQUE INDEX {$p}fremd_eigen_teil ON {$p}fremd_eigen (netz) WHERE (netz IS NOT NULL)";
	} else {
		$aus[] = "CREATE TABLE {$p}fremd_eigen (a, b TEXT, c BLOB, d INTEGER, PRIMARY KEY (b)) WITHOUT ROWID";
		$aus[] = "INSERT INTO {$p}fremd_eigen VALUES (1, 'x', x'00ff', 5), ('text', 'y', 'text im blob', 'keine zahl'), (x'ff00', 'z', 7, 1.5)";
	}
	return $aus;
};
