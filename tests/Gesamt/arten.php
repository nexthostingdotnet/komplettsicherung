<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Alle Spaltenarten mit Randwerten zwischen MariaDB/MySQL, PostgreSQL und SQLite hin und her: neun Paare, je einmal mit dem Aufbau des
 * Ziels als Vorlage und einmal übersetzt. Je Zeile ein Wert; jeder muss genau ankommen oder als angepasst gemeldet sein. Danach wird
 * in der neuen Tabelle je Spaltenart ein Wert verfälscht: Die Prüfung muss jedes Mal anschlagen.
 *   php arten.php <app-ordner> <ksgN mit mariadb> <ksgN mit pgsql>      als Nutzer nc, ohne Nextcloud
 * Legt in deren Datenbanken Tabellen mit dem Präfix kspr_ an und löscht sie wieder. Die SQLite-Datei liegt im Temp-Ordner.
 */

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankRueckholung;
use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Datenbank\Dump;
use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\SchemaLeser;
use OCA\Komplettsicherung\Datenbank\TabellenLeser;
use OCA\Komplettsicherung\Datenbank\Verbindung;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Datenbank\Zeilenform;
use OCA\Komplettsicherung\Datenbank\Zeilensumme;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;

[, $app, $maria, $postgres] = $argv;
foreach ([$maria, $postgres] as $i) {
	if (preg_match('/\Aksg[1-4]\z/', $i) !== 1) {
		exit("nur ksg1 bis ksg4\n");
	}
}
spl_autoload_register(static function (string $k) use ($app): void {
	foreach (['OCA\\Komplettsicherung\\Tests\\' => '/tests/', 'OCA\\Komplettsicherung\\' => '/lib/'] as $vorn => $o) {
		if (str_starts_with($k, $vorn)) {
			require $app . $o . str_replace('\\', '/', substr($k, strlen($vorn))) . '.php';
			return;
		}
	}
});

/** Verbindung zu einer der drei Datenbanken, mit eigenem Präfix neben den Tabellen der Testinstanz */
final class Fabrik extends VerbindungFabrik {
	public function __construct(
		private string $sorte,
		private \Closure $pdo,
		private string $pfad = '',
	) {
	}
	#[\Override]
	public function pruefen(): void {
	}
	#[\Override]
	public function art(): string {
		return $this->sorte;
	}
	#[\Override]
	public function praefix(): string {
		return 'kspr_';
	}
	#[\Override]
	public function datei(): string {
		return $this->pfad;
	}
	#[\Override]
	public function neu(): Verbindung {
		return new Verbindung(($this->pdo)(), $this->sorte, 'kspr_');
	}
}

$konfig = static function (string $i): array {
	$CONFIG = [];
	require "/srv/nc/$i/web/config/config.php";
	return $CONFIG;
};
$tmp = sys_get_temp_dir() . '/ksg-arten-' . getmypid();
mkdir($tmp, 0700);
$fehler = static fn (\PDO $p): \PDO => $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION) ? $p : $p;
$m = $konfig($maria);
$p = $konfig($postgres);
$M = Verbindung::MYSQL;
$P = Verbindung::PGSQL;
$S = Verbindung::SQLITE;
$fabriken = [
	$M => new Fabrik($M, static fn (): PDO => $fehler(new PDO('mysql:unix_socket=' . explode(':', $m['dbhost'])[1] . ";dbname={$m['dbname']};charset=utf8mb4", $m['dbuser'], $m['dbpassword']))),
	$P => new Fabrik($P, static fn (): PDO => $fehler(new PDO("pgsql:host=localhost;dbname={$p['dbname']}", $p['dbuser'], $p['dbpassword'], [PDO::PGSQL_ATTR_DISABLE_PREPARES => true]))),
	$S => new Fabrik($S, static fn (): PDO => $fehler(new PDO("sqlite:$tmp/owncloud.db")), "$tmp/owncloud.db"),
];

// Dieselben Typen, die Nextcloud (Doctrine) auf der jeweiligen Datenbank anlegt; „einfach“ kommt nur aus eigenem SQL von Apps
$typen = [
	'fest' => ['CHAR(40)', 'CHAR(40)', 'CHAR(40)'],
	'wort' => ['VARCHAR(64)', 'VARCHAR(64)', 'VARCHAR(64)'],
	'lang' => ['LONGTEXT', 'TEXT', 'CLOB'],
	'dezimal' => ['NUMERIC(20,6)', 'NUMERIC(20,6)', 'NUMERIC(20, 6)'],
	'gleit' => ['DOUBLE PRECISION', 'DOUBLE PRECISION', 'DOUBLE PRECISION'],
	'einfach' => ['FLOAT', 'REAL', 'REAL'],
	'ja' => ['TINYINT(1)', 'BOOLEAN', 'BOOLEAN'],
	'datum' => ['DATE', 'DATE', 'DATE'],
	'zeit' => ['DATETIME', 'TIMESTAMP(0) WITHOUT TIME ZONE', 'DATETIME'],
	'zone' => ['DATETIME', 'TIMESTAMP(0) WITH TIME ZONE', 'DATETIME'],
	'uhr' => ['TIME', 'TIME(0) WITHOUT TIME ZONE', 'TIME'],
	'roh' => ['LONGBLOB', 'BYTEA', 'BLOB'],
	'bin' => ['BINARY(16)', 'BYTEA', 'BLOB'],
	'json' => ['JSON', 'JSON', 'CLOB'],
	'gross' => ['BIGINT', 'BIGINT', 'BIGINT'],
	'ohne' => ['BIGINT UNSIGNED', 'BIGINT', 'BIGINT UNSIGNED'],
	'klein' => ['SMALLINT', 'SMALLINT', 'SMALLINT'],
];
$spalte = [$M => 0, $P => 1, $S => 2];
$alle = [$M, $P, $S];
$bytes = implode('', array_map(chr(...), range(0, 255)));
mt_srand(7);
/** @var list<array{string, mixed, 2?: list<string>, 3?: array<string, mixed>}> $faelle Spalte, Wert, Quellen, je Ziel angepasster Wert */
$faelle = [
	['fest', 'abc'], ['fest', ''], ['fest', str_repeat('f', 40)], ['fest', 'ä😀'], ['fest', ' vorn'],
	['wort', ''], ['wort', ' '], ['wort', 'hinten  '], ['wort', "\t\\N"], ['wort', 'NULL'], ['wort', '0'], ['wort', str_repeat('😀', 64)], ['wort', "a\u{0308} \u{200d} \u{2028}"],
	['wort', "a\0b", [$M, $S], [$P => 'ab']], ['wort', str_repeat('ä', 70), [$S], [$M => str_repeat('ä', 64), $P => str_repeat('ä', 64)]], ['wort', "x\xff", [$S], [$M => 'x?', $P => 'x?']],
	['lang', ''], ['lang', "Zeile\r\nzwei '\"\\ 😀"], ['lang', str_repeat('lang ß ', 40000)], ['lang', 'hinten  '],
	['dezimal', '0'], ['dezimal', '1.5'], ['dezimal', '100'], ['dezimal', '0.1'], ['dezimal', '-0.000001'], ['dezimal', '0.000001'], ['dezimal', '0.000010'], ['dezimal', '12345678901234'], ['dezimal', '1234567890.12'],
	['dezimal', '12345678901234.123456', [$M, $P], [$S => 12345678901234.123456]], ['dezimal', '-99999999999999.999999', [$M, $P], [$S => -1e14]],
	['dezimal', 0.1234567, [$S], [$M => '0.123457', $P => '0.123457']], ['dezimal', 1e20, [$S], [$M => '99999999999999.999999', $P => '99999999999999.999999']], ['dezimal', 'abc', [$S], [$M => null, $P => null]],
	['gleit', 0.0], ['gleit', -0.0], ['gleit', 1 / 7], ['gleit', 0.1 + 0.2], ['gleit', 1e-300], ['gleit', -PHP_FLOAT_MAX], ['gleit', PHP_FLOAT_MIN], ['gleit', 1e15], ['gleit', 13.737262999999999], ['gleit', 51.05040880000001],
	['gleit', INF, [$P, $S], [$M => PHP_FLOAT_MAX]], ['gleit', -INF, [$P, $S], [$M => -PHP_FLOAT_MAX]], ['gleit', NAN, [$P], [$M => null, $S => null]],
	['einfach', 1.5], ['einfach', 0.1], ['einfach', 3.25e20],
	['ja', 1], ['ja', 0], ['ja', 2, [$M, $S], [$P => 1]], ['ja', -1, [$M, $S], [$P => 1]],
	['datum', '2026-12-24'], ['datum', '1000-01-01'], ['datum', '9999-12-31'], ['datum', '1969-12-31'], ['datum', '2024-02-29'],
	['datum', '0000-00-00', [$M, $S], [$P => null]], ['datum', 'infinity', [$P], [$M => '9999-12-31']], ['datum', '0044-03-15 BC', [$P], [$M => '0001-01-01']], ['datum', '2023-02-29', [$S], [$M => null, $P => null]],
	['zeit', '2026-03-29 02:30:00'], ['zeit', '1970-01-01 00:00:01'], ['zeit', '2038-01-20 00:00:00'], ['zeit', '0000-00-00 00:00:00', [$M, $S], [$P => null]],
	['zeit', '2026-01-01 10:00:00.75', [$S], [$M => '2026-01-01 10:00:00', $P => '2026-01-01 10:00:00']], ['zeit', 'gestern', [$S], [$M => null, $P => null]], ['zeit', '', [$S], [$M => null, $P => null]],
	['zone', '2026-06-01 12:00:00'], ['zone', '2026-12-31 23:59:59'],
	['uhr', '00:00:00'], ['uhr', '23:59:59'], ['uhr', '08:05:00'], ['uhr', '-12:00:00', [$M, $S], [$P => '00:00:00']], ['uhr', '800:00:00', [$M, $S], [$P => '23:59:59']],
	['roh', $bytes], ['roh', ''], ['roh', "\\x41\\'\0"], ['roh', random_bytes(300000)],
	['bin', random_bytes(14) . "\0\0"], ['bin', str_repeat("\0", 16)],
	['json', '{"b":1,"a":[1,2.5,null,true]}'], ['json', '[]'], ['json', '{}'], ['json', '{"a":{},"b":[]}'], ['json', '"x"'], ['json', 'null'], ['json', '{"😀":"\u00e4 \\\\ /"}'],
	['json', '', [$S], [$M => '""', $P => '""']], ['json', '{kaputt', [$S], [$M => '"{kaputt"', $P => '"{kaputt"']],
	['gross', PHP_INT_MAX], ['gross', PHP_INT_MIN], ['gross', 0], ['gross', 9007199254740993], ['ohne', PHP_INT_MAX],
	['ohne', '18446744073709551615', [$M], [$P => PHP_INT_MAX, $S => PHP_INT_MAX]],
	['klein', 32767], ['klein', -32768], ['klein', 40000, [$S], [$M => 32767, $P => 32767]], ['klein', 1.5, [$S], [$M => 2, $P => 2]], ['klein', 'x', [$S], [$M => null, $P => null]],
];
for ($i = 0; $i < 300; $i++) {
	$faelle[] = ['gleit', mt_rand() / 7];
}
foreach (array_keys($typen) as $s) {
	$faelle[] = [$s, null];
}
// Nur eine Spaltenart, zum Eingrenzen
$faelle = array_values(array_filter($faelle, static fn (array $f): bool => in_array(getenv('SPALTE'), [false, '', $f[0]], true)));

$anlegen = static function (Verbindung $db) use ($typen, $spalte): void {
	$db->ausfuehren('DROP TABLE IF EXISTS kspr_art');
	$t = [];
	foreach ($typen as $s => $je) {
		$t[] = $db->maskiert($s) . ' ' . $je[$spalte[$db->art]] . ' NULL';
	}
	$db->ausfuehren('CREATE TABLE kspr_art (id INTEGER NOT NULL PRIMARY KEY, ' . implode(', ', $t) . ')' . ($db->art === Verbindung::MYSQL ? ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : ''));
};
$lesen = static function (Verbindung $db, string $ort) use ($faelle): array {
	$aus = [];
	foreach ($db->zeilen('SELECT * FROM ' . $ort) as $z) {
		$w = $z[$faelle[(int)$z['id']][0]];
		$aus[(int)$z['id']] = is_resource($w) ? (string)stream_get_contents($w) : $w;
	}
	return $aus;
};
/** Eigene Vergleichsform, bewusst nicht die der App */
$form = static function (string $spalte, mixed $w): mixed {
	if ($w === null) {
		return null;
	}
	return match ($spalte) {
		'fest' => rtrim((string)$w),
		'dezimal' => is_string($w) && str_contains($w, '.') ? rtrim(rtrim($w, '0'), '.') : (is_float($w) && floor($w) !== $w ? rtrim(rtrim(sprintf(abs($w) < 1 ? '%.7F' : '%.4F', $w), '0'), '.') : (is_float($w) ? sprintf('%.0F', $w) : (string)$w)),
		'gleit' => is_numeric($w) ? (float)$w + 0.0 : match ($w) {
			'Infinity' => INF, '-Infinity' => -INF, 'NaN' => 'NaN', default => is_float($w) && is_nan($w) ? 'NaN' : $w
		},
		'einfach' => unpack('f', pack('f', (float)$w))[1],
		'ja' => (int)$w,
		'zeit', 'zone' => preg_replace('/\+00$/', '', (string)$w),
		'json' => [json_decode((string)$w), json_last_error() === JSON_ERROR_NONE ? '' : $w],
		'gross', 'ohne', 'klein' => (string)$w,
		default => (string)$w,
	};
};

$schlecht = 0;
$melden = static function (string $text) use (&$schlecht): void {
	$schlecht++;
	echo '    FALSCH ', mb_substr($text, 0, 300), "\n";
};
$zeigen = static fn (mixed $w): string => is_string($w) && preg_match('//u', $w) !== 1 ? 'hex ' . bin2hex(substr($w, 0, 20)) : mb_substr((string)json_encode($w, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 80);

$dumps = [];
foreach ($fabriken as $art => $f) {
	$db = $f->neu();
	$db->sitzung(true);
	$db->gleitgenau();
	$anlegen($db);
	foreach ($faelle as $id => $fall) {
		if (!in_array($art, $fall[2] ?? $alle, true)) {
			continue;
		}
		[$s, $w] = $fall;
		$s2 = $db->vorbereiten('INSERT INTO kspr_art (id, ' . $db->maskiert($s) . ') VALUES (?, ' . ($art === $S && is_float($w) ? 'ks_zahl(?)' : '?') . ')');
		$s2->bindValue(1, $id, PDO::PARAM_INT);
		$gebunden = match (true) {
			!is_float($w) => $w,
			$art === $S => Verbindung::gleit($w),
			is_finite($w) => json_encode($w),
			default => is_nan($w) ? 'NaN' : ($w > 0 ? 'Infinity' : '-Infinity'),
		};
		$s2->bindValue(2, $s === 'ja' && $art === $P && $w !== null ? ($w ? 't' : 'f') : $gebunden, $w === null ? PDO::PARAM_NULL : (is_int($w) && $s !== 'ja' ? PDO::PARAM_INT : ($s === 'roh' || $s === 'bin' ? PDO::PARAM_LOB : PDO::PARAM_STR)));
		$s2->execute();
	}
	$quelle = $lesen($db, 'kspr_art');
	$db->schliessen();
	$ablage = new TestAblage($tmp . '/ablage-' . $art);
	$dumps[$art] = [$ablage, (new DatenbankSicherung($f))->schritt($ablage, [], new Zeitbudget(null))['ergebnis'], $quelle];
}

$privat = static fn (string $n): \ReflectionMethod => new \ReflectionMethod(DatenbankRueckholung::class, $n);
foreach ($fabriken as $von => $_) {
	foreach ($fabriken as $nach => $f) {
		foreach ($von === $nach ? [false] : [true, false] as $vorlage) {
			[$ablage, $ergebnis, $quelle] = $dumps[$von];
			$vorher = $schlecht;
			$gemeldet = [];
			$dump = Dump::lesen($ablage, $ergebnis);
			$ort = Einspielort::fuer($f, 'ab12cd34', ['art'], ['art']);
			$hier = [];
			if ($vorlage) {
				$db = $f->neu();
				foreach (SchemaLeser::fuer($db)->lesen() as $t) {
					$hier[$t->name] = $t;
				}
				$db->schliessen();
			}
			$name = sprintf('%-6s -> %-6s %s', $von, $nach, $vorlage ? 'Aufbau des Ziels' : ($von === $nach ? 'gleiche Art' : 'übersetzt'));
			try {
				(new DatenbankRueckholung())->einspielen($ablage, $dump, $ort, $hier, [], static function (string $t, array $angepasst = []) use (&$gemeldet): void {
					$gemeldet = $angepasst;
				});
			} catch (DatenbankFehler $e) {
				$melden($name . ': ' . $e->getMessage() . ' ' . $e->stelle());
				$ort->zurueck([]);
				continue;
			}
			$db = $ort->oeffnen();
			$db->sitzung(true);
			$ist = $lesen($db, $ort->ort($db, 'art'));
			$erwartet = [];
			foreach ($quelle as $id => $w) {
				$fall = $faelle[$id];
				$soll = $form($fall[0], $w);
				// Ohne Vorlage wird aus CLOB wieder ein Textfeld, das auch kein JSON fasst
				if ($von !== $nach && array_key_exists($nach, $fall[3] ?? []) && ($fall[0] !== 'json' || $vorlage)) {
					$soll = $form($fall[0], $fall[3][$nach]);
					$erwartet[$fall[0]] = ($erwartet[$fall[0]] ?? 0) + 1;
				}
				if (!array_key_exists($id, $ist) || serialize($form($fall[0], $ist[$id])) !== serialize($soll)) {
					$melden("$fall[0]: " . $zeigen($w) . ' wurde ' . $zeigen($ist[$id] ?? null) . ' statt ' . $zeigen($soll));
				}
			}
			ksort($erwartet);
			ksort($gemeldet);
			if ($erwartet !== $gemeldet) {
				$melden('gemeldet ' . json_encode($gemeldet) . ' statt ' . json_encode($erwartet));
			}

			// Verfälschen: Die Prüfung liest die neue Tabelle und muss jede einzelne Änderung sehen
			$ziel = $von === $nach ? $dump->tabellen['art'] : ($vorlage ? $hier['art'] : $dump->tabellen['art']);
			$wo = $ort->ort($db, 'art');
			$stand = static function () use ($db, $ziel, $wo): string {
				$sum = new Zeilensumme();
				$z = new Zeilenform($ziel);
				$db->beginnen();
				foreach ((new TabellenLeser($db, $ziel, $wo))->lesen() as [$roh, $t, $b]) {
					$sum->dazu($z->schreiben($roh, $t, $b)[1]);
				}
				$db->festschreiben();
				return $sum->hex();
			};
			$soll = $stand();
			$pruefen = static fn () => $privat('pruefen')->invoke(new DatenbankRueckholung(), $db, $dump->tabellen['art'], $ziel, $wo, count($quelle), $soll);
			$pruefen();
			$erste = [];
			foreach ($faelle as $id => $fall) {
				if (isset($quelle[$id]) && isset($ist[$id]) && $form($fall[0], $ist[$id]) !== $form('dezimal', '0.000001')) {
					$erste[$fall[0]] ??= $id;
				}
			}
			$falsch = ['fest' => "'abd'", 'wort' => "' '", 'lang' => "' '", 'dezimal' => '0.000001', 'gleit' => '1e-300', 'einfach' => '1.5000001', 'ja' => $nach === $P ? 'false' : '0', 'datum' => "'2026-12-25'", 'zeit' => "'2026-03-29 02:30:01'",
				'zone' => "'2026-06-01 12:00:01'", 'uhr' => "'00:00:01'", 'roh' => $nach === $P ? "'\\x00'" : "x'00'", 'bin' => $nach === $P ? "'\\x00'" : "x'00'", 'json' => "'{\"b\":1,\"a\":[1,2.5,null,false]}'", 'gross' => '9223372036854775806', 'ohne' => '1', 'klein' => '32766'];
			$falsch = array_intersect_key($falsch, $erste);
			$gesehen = 0;
			foreach ([...array_map(static fn (string $s, string $w): array => [$s, $w], array_keys($falsch), $falsch), ...array_map(static fn (string $s): array => [$s, 'NULL'], array_keys($falsch))] as [$s, $w]) {
				$db->beginnen();
				$db->ausfuehren("UPDATE $wo SET " . $db->maskiert($s) . " = $w WHERE id = " . $erste[$s]);
				$db->festschreiben();
				$neu = $lesen($db, $wo)[$erste[$s]];
				try {
					$pruefen();
					$melden("verfälscht und nicht bemerkt: $s = $w, war " . $zeigen($ist[$erste[$s]]) . ', ist ' . $zeigen($neu));
				} catch (DatenbankFehler $e) {
					$gesehen += $e->getMessage() === DatenbankFehler::PRUEFSUMME ? 1 : 0;
					$db->verwerfen();
				}
				$soll = $stand();
			}
			$db->schliessen();
			$ort->zurueck([]);
			printf("%s %s: %d Werte, angepasst %s, %d Verfälschungen erkannt\n", $schlecht === $vorher ? 'gut   ' : 'FEHLER', $name, count($quelle), $gemeldet === [] ? 'keine' : array_sum($gemeldet), $gesehen);
		}
	}
}
foreach ($fabriken as $f) {
	$db = $f->neu();
	$db->ausfuehren('DROP TABLE IF EXISTS kspr_art');
	$db->schliessen();
}
exec('rm -rf ' . escapeshellarg($tmp));
echo $schlecht === 0 ? "alles gut\n" : "$schlecht falsch\n";
exit($schlecht === 0 ? 0 : 1);
