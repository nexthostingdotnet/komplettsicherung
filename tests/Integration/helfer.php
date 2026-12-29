<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * Helfer für die Proben auf einer Testinstanz, läuft als deren Nutzer:
 *   php helfer.php <web-ordner> einrichten     Ablage anlegen und bestätigen; der Notfallschlüssel liegt danach nur in <instanz>/ziel-notfall/
 *   php helfer.php <web-ordner> verbinden      mit diesem Schlüssel neu verbinden
 *   php helfer.php <web-ordner> vergleichen <stand|letzter> <pfad>   jede Datei unter daten/<pfad> aus dem Stand mit der Platte vergleichen
 *   php helfer.php <web-ordner> lauf           der letzte Lauf
 */

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\Staende;

[, $web, $was] = $argv;
define('OC_CONSOLE', 1);
require $web . '/lib/base.php';
OCP\Server::get(OCP\App\IAppManager::class)->loadApp('komplettsicherung');
$daten = OCP\Server::get(OCP\IConfig::class)->getSystemValueString('datadirectory');
$notiz = dirname($daten) . '/ziel-notfall/notfall.txt';

if ($was === 'einrichten') {
	$d = OCP\Server::get(AblageDienst::class);
	$schluessel = $d->anlegen();
	touch($notiz);
	chmod($notiz, 0600);
	file_put_contents($notiz, $schluessel);
	echo $d->notfallBestaetigen(explode('-', $schluessel)[(int)$d->notfallFrage() - 1]) ? "eingerichtet und bestätigt\n" : "Bestätigung gescheitert\n";
} elseif ($was === 'verbinden') {
	OCP\Server::get(AblageDienst::class)->verbinden((string)file_get_contents($notiz));
	$t = microtime(true);
	while (!OCP\Server::get(OCA\Komplettsicherung\Ablage\Verzeichnis::class)->laden(new OCA\Komplettsicherung\Lauf\Zeitbudget(20))) {
	}
	printf("Verzeichnis geladen in %.1f s\n", microtime(true) - $t);
	echo "verbunden\n";
} elseif ($was === 'vergleichen') {
	$leser = OCP\Server::get(BaumLeser::class);
	$quelle = OCP\Server::get(BlockQuelle::class);
	$zahl = $bytes = $falsch = 0;
	$geh = function (string $baum, string $pfad) use (&$geh, &$zahl, &$bytes, &$falsch, $leser, $quelle): void {
		$da = array_fill_keys(array_diff(scandir($pfad), ['.', '..']), true);
		foreach ($leser->roh($baum) as $e) {
			$p = $pfad . '/' . $e['name'];
			unset($da[$e['name']]);
			if ($e['art'] === 'ordner') {
				$geh((string)$e['baum'], $p);
			} elseif ($e['art'] === 'datei') {
				$h = fopen($p, 'rb');
				$gut = $h !== false;
				foreach ($leser->dateiBloecke($e) as $id) {
					$b = $quelle->holen('d', $id);
					$gut = $gut && ($b === '' || stream_get_contents($h, strlen($b)) === $b);
					$bytes += strlen($b);
				}
				$gut = $gut && fgetc($h) === false && filemtime($p) === $e['mtime'] && filesize($p) === $e['groesse'];
				fclose($h);
				$zahl++;
				$falsch += $gut ? 0 : 1;
			}
		}
		$falsch += count($da);
	};
	$stand = $argv[3] === 'letzter' ? OCP\Server::get(Staende::class)->liste()[0]['id'] : $argv[3];
	$baum = OCP\Server::get(Staende::class)->lesen($stand)['wurzeln']['daten']['baum'];
	foreach (array_filter(explode('/', $argv[4])) as $teil) {
		$baum = $leser->finden($baum, [$teil])['baum'];
	}
	$t = microtime(true);
	$geh($baum, $daten . '/' . $argv[4]);
	printf("verglichen: %d Dateien, %.1f MB, abweichend oder zu viel: %d, %.1f s\n", $zahl, $bytes / 1048576, $falsch, microtime(true) - $t);
	exit($falsch === 0 ? 0 : 1);
} elseif ($was === 'lauf') {
	$r = OCP\Server::get(OCP\IDBConnection::class)->executeQuery('SELECT * FROM *PREFIX*ks_lauf ORDER BY id DESC LIMIT 1')->fetch();
	$e = json_decode((string)($r['ergebnis'] ?? ''), true) ?: [];
	echo json_encode(['zustand' => $r['zustand'] ?? null, 'fehler' => $r['fehler'] ?? null, 'dauer' => ($r['beendet'] ?? 0) - ($r['begonnen'] ?? 0), 'abstuerze' => $r['abstuerze'] ?? null,
		'vollstaendig' => $e['vollstaendig'] ?? null, 'voll' => $e['voll'] ?? null, 'pruefung_fehler' => $e['pruefung_fehler'] ?? null, 'neu_bytes' => $e['neu_bytes'] ?? null, 'luecken' => $e['luecken'] ?? null, 'zaehler' => $e['zaehler'] ?? null]), "\n";
}
