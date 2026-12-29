<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Inhalt der ganzen Datenbank einer Testinstanz, unabhängig von der Art der Datenbank vergleichbar (als Nutzer nc, ohne Nextcloud):
 *   php db.php <instanz> <datei>        je Tabelle Zeilenzahl und Prüfsumme jeder Zeile (Wahrheitswerte als 0/1, Binärdaten als Bytes,
 *                                       CHAR ohne die Füllung von PostgreSQL, Kommazahlen auf 15 Stellen wie bei SQLite)
 *   php db.php - <a> <b> [<tabelle>…]   vergleichen; genannte Tabellen dürfen abweichen und werden nur gezählt
 */

[, $instanz, $datei] = $argv;
if ($instanz === '-') {
	[$a, $b] = array_map(static fn (string $f): array => json_decode((string)file_get_contents($f), true, 512, JSON_THROW_ON_ERROR), [$argv[2], $argv[3]]);
	$egal = array_slice($argv, 4);
	$schlecht = $gut = $zeilen = 0;
	foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $t) {
		if (!isset($a[$t], $b[$t])) {
			echo in_array($t, $egal, true) ? '  (egal) ' : '  FEHLT ', $t, ' nur in ', isset($a[$t]) ? 'A' : 'B', ', Zeilen ', count($a[$t] ?? $b[$t]), "\n";
			$schlecht += in_array($t, $egal, true) ? 0 : 1;
			continue;
		}
		$nurA = array_diff_key($a[$t], $b[$t]);
		$nurB = array_diff_key($b[$t], $a[$t]);
		if ($nurA === [] && $nurB === []) {
			$gut++;
			$zeilen += count($a[$t]);
			continue;
		}
		$e = in_array($t, $egal, true);
		$schlecht += $e ? 0 : 1;
		printf("  %s %s: %d / %d Zeilen, nur A %d, nur B %d\n", $e ? '(egal)' : 'ANDERS', $t, count($a[$t]), count($b[$t]), count($nurA), count($nurB));
		foreach ($e ? [] : [...array_slice($nurA, 0, 3), ...array_slice($nurB, 0, 3)] as $z) {
			echo '      ', mb_substr($z, 0, 300), "\n";
		}
	}
	echo "Tabellen gleich: $gut mit $zeilen Zeilen, unerwartet anders: $schlecht\n";
	exit($schlecht === 0 ? 0 : 1);
}
if (preg_match('/\Aksg[1-4]\z/', $instanz) !== 1) {
	exit("nur ksg1 bis ksg4\n");
}
$CONFIG = [];
require "/srv/nc/$instanz/web/config/config.php";
$p = $CONFIG['dbtableprefix'] ?? 'oc_';
$art = $CONFIG['dbtype'];
if ($art === 'mysql') {
	$sock = explode(':', $CONFIG['dbhost'])[1];
	$db = new PDO("mysql:unix_socket=$sock;dbname={$CONFIG['dbname']};charset=utf8mb4", $CONFIG['dbuser'], $CONFIG['dbpassword'], [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
	$liste = 'SELECT table_name FROM information_schema.tables WHERE table_schema = database()';
} elseif ($art === 'pgsql') {
	$db = new PDO("pgsql:host=localhost;dbname={$CONFIG['dbname']}", $CONFIG['dbuser'], $CONFIG['dbpassword']);
	$liste = "SELECT tablename FROM pg_tables WHERE schemaname = 'public'";
} else {
	$db = new PDO('sqlite:' . $CONFIG['datadirectory'] . '/' . ($CONFIG['dbname'] ?? 'owncloud') . '.db');
	$liste = "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$gefuellt = $art === 'pgsql' ? $db->query("SELECT table_name || '.' || column_name FROM information_schema.columns WHERE table_schema = 'public' AND data_type = 'character'")->fetchAll(PDO::FETCH_COLUMN) : [];
$aus = [];
foreach ($db->query($liste)->fetchAll(PDO::FETCH_COLUMN) as $t) {
	if (!str_starts_with($t, $p) || str_starts_with($t, $p . 'ks_')) {
		continue;
	}
	$q = $art === 'mysql' ? "`$t`" : "\"$t\"";
	$r = $db->query("SELECT * FROM $q");
	$zeilen = [];
	while ($z = $r->fetch(PDO::FETCH_ASSOC)) {
		ksort($z);
		foreach ($z as $k => $w) {
			if (is_resource($w)) {
				$w = (string)stream_get_contents($w);
			}
			$z[$k] = match (true) {
				$w === null => null,
				is_bool($w) => $w ? '1' : '0',
				is_float($w) => sprintf('%.15G', $w),
				in_array("$t.$k", $gefuellt, true) => rtrim($w, ' '),
				is_string($w) && preg_match('/^-?\d+\.\d+$|^-?\d(\.\d+)?e[+-]?\d+$/i', $w) === 1 => sprintf('%.15G', (float)$w),
				default => (string)$w,
			};
		}
		$s = json_encode($z, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		// Ungültiges UTF-8 wird in der Anzeige ersetzt, zählt aber in der Prüfsumme
		$h = hash('xxh128', serialize($z));
		$zeilen[$h . (isset($zeilen[$h]) ? '-' . count($zeilen) : '')] = mb_substr((string)$s, 0, 400);
	}
	$aus[substr($t, strlen($p))] = $zeilen;
}
ksort($aus);
file_put_contents($datei, json_encode($aus, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
echo count($aus), ' Tabellen, ', array_sum(array_map('count', $aus)), " Zeilen\n";
