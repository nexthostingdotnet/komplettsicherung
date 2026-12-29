<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Fingerabdruck aller Tabellen einer Test-Nextcloud, ohne Code der App: jede Zeile mit SELECT * gelesen und gehasht.
 *   php abdruck.php <web-ordner> <ausgabe.json>            schreibt den Abdruck
 *   php abdruck.php --vergleich <a.json> <b.json>          nennt Tabellen mit Unterschieden
 */

function verbinden(array $c): PDO {
	$art = $c['dbtype'];
	if ($art === 'mysql') {
		[$host, $sock] = explode(':', $c['dbhost'] . ':');
		return new PDO('mysql:' . ($sock !== '' ? "unix_socket=$sock" : "host=$host") . ';dbname=' . $c['dbname'] . ';charset=utf8mb4', $c['dbuser'], $c['dbpassword']);
	}
	if ($art === 'pgsql') {
		return new PDO('pgsql:host=' . $c['dbhost'] . ';dbname=' . $c['dbname'], $c['dbuser'], $c['dbpassword']);
	}
	return new PDO('sqlite:' . $c['datadirectory'] . '/' . ($c['dbname'] ?? 'owncloud') . '.db');
}

if ($argv[1] === '--vergleich') {
	$a = json_decode((string)file_get_contents($argv[2]), true);
	$b = json_decode((string)file_get_contents($argv[3]), true);
	$gleich = 0;
	foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $t) {
		$x = $a[$t] ?? null;
		$y = $b[$t] ?? null;
		if ($x === null || $y === null) {
			echo "$t: nur in " . ($x === null ? 'B' : 'A') . "\n";
		} elseif ($x !== $y) {
			$fehlt = count($x) - count(array_intersect_key($x, $y));
			$neu = count($y) - count(array_intersect_key($y, $x));
			echo "$t: " . array_sum($x) . ' / ' . array_sum($y) . " Zeilen, $fehlt nur in A, $neu nur in B\n";
		} else {
			$gleich++;
		}
	}
	echo "gleich: $gleich Tabellen, " . array_sum(array_map(array_sum(...), $a)) . " Zeilen in A\n";
	exit;
}

$CONFIG = [];
require $argv[1] . '/config/config.php';
$pdo = verbinden($CONFIG);
$p = $CONFIG['dbtableprefix'] ?? 'oc_';
$tabellen = match ($CONFIG['dbtype']) {
	'mysql' => "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
	'pgsql' => 'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()',
	default => "SELECT name FROM sqlite_master WHERE type = 'table'",
};
$aus = [];
foreach ($pdo->query($tabellen)->fetchAll(PDO::FETCH_COLUMN) as $t) {
	if (!str_starts_with($t, $p)) {
		continue;
	}
	$zeilen = [];
	$s = $pdo->query('SELECT * FROM ' . ($CONFIG['dbtype'] === 'mysql' ? "`$t`" : "\"$t\""));
	while ($z = $s->fetch(PDO::FETCH_ASSOC)) {
		ksort($z);
		$h = '';
		foreach ($z as $k => $w) {
			$h .= $k . '=' . (is_resource($w) ? stream_get_contents($w) : ($w === null ? "\0NULL" : (is_float($w) ? json_encode($w) : (string)$w))) . "\0";
		}
		$h = substr(hash('sha256', $h), 0, 24);
		$zeilen[$h] = ($zeilen[$h] ?? 0) + 1;
	}
	ksort($zeilen);
	$aus[substr($t, strlen($p))] = $zeilen;
}
ksort($aus);
file_put_contents($argv[2], json_encode($aus));
echo count($aus) . ' Tabellen, ' . array_sum(array_map(array_sum(...), $aus)) . " Zeilen\n";
