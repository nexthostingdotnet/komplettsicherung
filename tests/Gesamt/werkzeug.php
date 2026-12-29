<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Bedient die App in einer Test-Nextcloud des Gesamttests mit den echten Speicherzielen (als Nutzer nc):
 *   php werkzeug.php <instanz> ziel s3|s3direkt|sftp|ftp|smb|ordner <bereich>   Ziel prüfen und speichern (ftp und smb nach umgebung.sh mehr)
 *   php werkzeug.php <instanz> ziel netz <s3|sftp|webdav>    echter Speicher im Internet, Zugang in $K/netz.json (bucket; je Art geheim, dazu id oder nutzer)
 *   php werkzeug.php <instanz> ziel webdav <bereich> <ksg1..4>   Konto „ziel“ auf einer anderen Testinstanz, Kennwort in $K/not/ziel-<ksg>
 *   php werkzeug.php <instanz> einrichten <bereich>            neue Ablage, Notfallschlüssel nach $K/notfall-<bereich>, bestätigen
 *   php werkzeug.php <instanz> verbinden <bereich>             vorhandene Ablage mit dem Notfallschlüssel öffnen
 *   php werkzeug.php <instanz> passwort <bereich>              zufälliges Passwort für die Ablage setzen, liegt in $K/passwort-<bereich>
 *   php werkzeug.php <instanz> verbindenpw <bereich>           wie „verbinden“, aber mit dem Passwort
 *   php werkzeug.php <instanz> dateien <anzahl> <groesse>      Zufallsdateien für aenne, in Ordnern zu 100
 *   php werkzeug.php <instanz> staende                         IDs und Eckdaten der Stände
 *   php werkzeug.php <instanz> inhalt <stand> <datei>          alle Pfade eines Stands mit Größe
 *   php werkzeug.php <instanz> standsummen <stand> <datei>      wie „summen“, aber aus den Blöcken am Ziel: jede Datei des Stands lesen, entschlüsseln, Prüfsumme
 *   php werkzeug.php <instanz> wo <stand> <pfad>              in welchen Packs die Blöcke einer Datei liegen (Pfad ab Datenverzeichnis)
 *   php werkzeug.php <instanz> amziel liste <anfang> | kippen <name> [<stelle>] | weg <name> | holen|legen <name> <datei>   am Ziel etwas ansehen, beschädigen, löschen, sichern, zurücklegen
 *   php werkzeug.php <instanz> last <sekunden> <journal>       hochladen, löschen, umbenennen, verschieben, überschreiben unter Last
 *   php werkzeug.php <instanz> lastpruefen <stand> <journal>   steht alles, was die ganze Zeit da war, im Stand?
 *   php werkzeug.php <instanz> summen <datei> [<unterordner>]  Prüfsumme, Größe und Zeit jeder Datei im Datenverzeichnis
 *   php werkzeug.php <instanz> cache                           Dateicache gegen die Platte: fehlende und überzählige Einträge
 *   php werkzeug.php <instanz> tag <n> <mb> <promille>         Tag n simulieren (0 = Bestand anlegen): Dateien ändern, mit gestellter Uhr sichern, Ziel vermessen
 *   php werkzeug.php <instanz> bericht                         eine Zeile zum letzten Lauf: Ergebnis, Prüfung, Aufräumen, Umpacken, Größe am Ziel
 *   php werkzeug.php <instanz> lage                            letzter Lauf und Register
 *   php werkzeug.php - vergleich <a> <b>                       zwei Summenlisten vergleichen
 */

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\Zielpruefung;
use OCP\Server;

[, $instanz, $was] = $argv;
$K = '/srv/nc-dev/ksg';
$a = array_slice($argv, 3);

if ($was === 'vergleich') {
	[$x, $y] = array_map(static fn (string $f): array => json_decode((string)file_get_contents($f), true), $a);
	$nurA = array_diff_key($x, $y);
	$nurB = array_diff_key($y, $x);
	$anders = array_filter(array_keys(array_intersect_key($x, $y)), static fn ($k): bool => $x[$k] !== $y[$k]);
	printf("Dateien: %d / %d, nur in A: %d, nur in B: %d, anders: %d\n", count($x), count($y), count($nurA), count($nurB), count($anders));
	foreach ([['nur A', array_keys($nurA)], ['nur B', array_keys($nurB)], ['anders', $anders]] as [$t, $l]) {
		foreach (array_slice($l, 0, 8) as $k) {
			echo "  $t: $k\n";
		}
	}
	exit($nurA === [] && $nurB === [] && $anders === [] ? 0 : 1);
}

if (preg_match('/\Aksg[1-4]\z/', $instanz) !== 1) {
	exit("nur ksg1 bis ksg4\n");
}
$web = "/srv/nc/$instanz/web";
if ($was === 'summen') {
	$CONFIG = [];
	require "$web/config/config.php";
	$d = $CONFIG['datadirectory'];
	$id = $CONFIG['instanceid'];
	$aus = [];
	$start = $d . (isset($a[1]) ? '/' . $a[1] : '');
	$aussen = "#\A(appdata_$id/(preview|js|css|dav-photocache|appstore|komplettsicherung)(/|\z)|appdata_(?!$id)|updater-|komplettsicherung-|[^/]+\.log\z|owncloud\.db|[^/]+/(uploads|cache)(/|\z))#";
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($start, FilesystemIterator::SKIP_DOTS)) as $f) {
		$n = str_replace("appdata_$id/", 'appdata/', substr($f->getPathname(), strlen($d) + 1));
		if ($f->isLink() || preg_match($aussen, substr($f->getPathname(), strlen($d) + 1)) === 1 || in_array($n, ['.ncdata', '.ocdata', '.htaccess', 'index.html'], true)) {
			continue;
		}
		$aus[$n] = [$f->getSize(), $f->getMTime(), hash_file('xxh128', $f->getPathname())];
	}
	ksort($aus);
	file_put_contents($a[0], json_encode($aus, JSON_INVALID_UTF8_SUBSTITUTE));
	printf("%d Dateien, %.1f MB\n", count($aus), array_sum(array_column($aus, 0)) / 1048576);
	exit;
}

define('OC_CONSOLE', 1);
chdir($web);
require $web . '/lib/base.php';
Server::get(\OCP\App\IAppManager::class)->loadApp('komplettsicherung');
$db = Server::get(\OCP\IDBConnection::class);
$zahl = static fn (string $sql): string => (string)$db->executeQuery($sql)->fetchOne();

switch ($was) {
	case 'ziel':
		$z = json_decode((string)file_get_contents("$K/zugang.json"), true);
		$fabrik = Server::get(ZielFabrik::class);
		if ($a[0] === 'netz') {
			$n = json_decode((string)file_get_contents("$K/netz.json"), true);
			$x = $n[$a[1]];
			$z = ['s3_id' => '', 's3_geheim' => '', 'sftp_nutzer' => '', 'sftp_passwort' => ''];
		}
		[$art, $werte] = match ($a[0]) {
			'netz' => [$a[1], match ($a[1]) {
				's3' => ['endpunkt' => 'https://s3.nexthosting.net', 'region' => 'eu-central', 'bucket' => $n['bucket'], 'ordner' => 's3', 'schluessel_id' => $x['id'], 'geheimer_schluessel' => $x['geheim'], 'pfadstil' => true],
				'sftp' => ['server' => 'sftp.nexthosting.net', 'port' => 22, 'nutzer' => $x['nutzer'], 'anmeldung' => 'passwort', 'passwort' => $x['geheim'],
					'ordner' => '/' . $n['bucket'] . '/sftp', 'host_schluessel' => $fabrik->hostSchluessel('sftp.nexthosting.net', 22, false)['schluessel']],
				'webdav' => ['adresse' => 'https://dav.nexthosting.net/' . $n['bucket'], 'nutzer' => $x['nutzer'], 'passwort' => $x['geheim'], 'ordner' => 'webdav'],
			}],
			's3', 's3direkt' => ['s3', ['endpunkt' => 'http://127.0.0.1:' . ($a[0] === 's3' ? 8208 : 8207), 'region' => 'garage', 'bucket' => 'eimer-' . $a[1], 'ordner' => 'sicherung',
				'schluessel_id' => $z['s3_id'], 'geheimer_schluessel' => $z['s3_geheim'], 'pfadstil' => true, 'eigenes_netz' => true, 'ohne_tls' => true]],
			'sftp' => ['sftp', ['server' => '127.0.0.1', 'port' => 8209, 'nutzer' => $z['sftp_nutzer'], 'anmeldung' => 'passwort', 'passwort' => $z['sftp_passwort'],
				'ordner' => 'sicherung-' . $a[1], 'eigenes_netz' => true, 'host_schluessel' => $fabrik->hostSchluessel('127.0.0.1', 8209, true)['schluessel']]],
			'ftp' => ['ftp', ['server' => 'localhost', 'port' => 8210, 'nutzer' => $z['sftp_nutzer'], 'passwort' => $z['sftp_passwort'], 'ordner' => 'ftp-' . $a[1], 'eigenes_netz' => true]],
			'smb' => ['smb', ['server' => '127.0.0.78', 'freigabe' => 'daten', 'nutzer' => $z['sftp_nutzer'], 'passwort' => $z['sftp_passwort'], 'ordner' => 'smb-' . $a[1], 'eigenes_netz' => true]],
			'webdav' => ['webdav', ['adresse' => 'http://localhost:' . (8202 + (int)substr($a[2], 3)) . '/remote.php/dav/files/ziel', 'nutzer' => 'ziel', 'passwort' => trim((string)file_get_contents("$K/not/ziel-$a[2]")),
				'ordner' => 'dav-' . $a[1], 'eigenes_netz' => true, 'ohne_tls' => true]],
			'ordner' => ['ordner', ['pfad' => "$K/ordner/" . $a[1]]],
		};
		try {
			$p = Server::get(Zielpruefung::class)->pruefen($fabrik->entwurf($art, $werte));
		} catch (\OCA\Komplettsicherung\Ziel\EingabeFehler $e) {
			echo $e->getMessage(), ' ', $e->serverText(), ' ', json_encode($e->felder(), JSON_UNESCAPED_UNICODE), "\n";
			exit(1);
		}
		foreach ($p['schritte'] as $s) {
			if ($s['ergebnis'] !== 'gut') {
				echo $s['schritt'], ': ', $s['ergebnis'], ' ', $s['code'], ' ', $s['server'], "\n";
			}
		}
		$fabrik->speichern($art, $werte);
		echo $art, ' ', $p['gut'] ? "gut, gespeichert\n" : "NICHT GUT\n";
		break;

	case 'einrichten':
		$d = Server::get(AblageDienst::class);
		$s = $d->anlegen();
		// wie Oberflaeche/Speicherwechsel: Die bisherigen Stände liegen woanders
		$laeufe = Server::get(\OCA\Komplettsicherung\Lauf\Laufablage::class);
		$laeufe->standWeg($laeufe->bekannteStaende());
		touch("$K/not/notfall-$a[0]");
		chmod("$K/not/notfall-$a[0]", 0600);
		file_put_contents("$K/not/notfall-$a[0]", $s);
		echo $d->notfallBestaetigen(explode('-', $s)[(int)$d->notfallFrage() - 1]) ? "eingerichtet und bestätigt\n" : "Bestätigung gescheitert\n";
		break;

	case 'passwort':
		touch("$K/not/passwort-$a[0]");
		chmod("$K/not/passwort-$a[0]", 0600);
		file_put_contents("$K/not/passwort-$a[0]", $s = 'ü ' . bin2hex(random_bytes(12)));
		Server::get(AblageDienst::class)->passwortSetzen($s);
		echo "Passwort gesetzt\n";
		break;

	case 'verbinden':
	case 'verbindenpw':
		$d = Server::get(AblageDienst::class);
		echo json_encode($d->erkennen()), "\n";
		$pw = $was === 'verbindenpw';
		$d->verbinden((string)file_get_contents("$K/not/" . ($pw ? 'passwort' : 'notfall') . "-$a[0]"), $pw);
		// wie Oberflaeche/Speicherwechsel: Die bisherigen Stände liegen woanders
		$laeufe = Server::get(\OCA\Komplettsicherung\Lauf\Laufablage::class);
		$laeufe->standWeg($laeufe->bekannteStaende());
		while (!Server::get(Verzeichnis::class)->laden(new Zeitbudget(20))) {
			echo "Verzeichnis …\n";
		}
		echo "verbunden\n";
		break;

	case 'dateien':
		$heim = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('aenne');
		$o = null;
		$basis = $heim->newFolder('Viele ' . bin2hex(random_bytes(3)));
		for ($i = 0; $i < (int)$a[0]; $i++) {
			if ($i % 100 === 0) {
				$o = $basis->newFolder('Ordner ' . intdiv($i, 100));
			}
			$o->newFile("Datei $i.bin", random_bytes(max(1, (int)((int)$a[1] * random_int(50, 150) / 100))));
		}
		echo $basis->getName(), "\n";
		break;

	case 'staende':
		foreach (Server::get(Staende::class)->liste() as $s) {
			echo json_encode(['id' => $s['id'], 'voll' => $s['voll'], 'ganz' => $s['vollstaendig'], 'genau' => $s['db_genau'], 'lesbar' => $s['lesbar'], 'fremd' => $s['fremd'], 'zaehler' => $s['zaehler'],
				'hinweise' => array_column($s['hinweise'], 'zahl', 'code')], JSON_UNESCAPED_UNICODE), "\n";
		}
		break;

	case 'inhalt':
		$stand = Server::get(Staende::class)->lesen($a[0]);
		$leser = Server::get(\OCA\Komplettsicherung\Ablage\BaumLeser::class);
		$aus = [];
		$tief = static function (string $baum, string $pfad) use (&$tief, &$aus, $leser): void {
			foreach ($leser->eintraege($baum) as $e) {
				if ($e['baum'] !== null) {
					$tief($e['baum'], $pfad . '/' . $e['name']);
				} else {
					$aus[$pfad . '/' . $e['name']] = $e['art'] === 'datei' ? [$e['groesse'], implode(' ', array_map(bin2hex(...), $e['bloecke']))] : [$e['art']];
				}
			}
		};
		foreach ($stand['wurzeln'] as $k => $w) {
			$tief($w['baum'], (string)$k);
		}
		file_put_contents($a[1], json_encode($aus, JSON_INVALID_UTF8_SUBSTITUTE));
		echo count($aus), " Einträge\n";
		break;

	case 'standsummen':
		$stand = Server::get(Staende::class)->lesen($a[0]);
		$leser = Server::get(\OCA\Komplettsicherung\Ablage\BaumLeser::class);
		$quelle = Server::get(\OCA\Komplettsicherung\Ablage\BlockQuelle::class);
		$appdata = 'appdata_' . $stand['instanceid'];
		$aus = [];
		$tief = static function (string $baum, string $pfad) use (&$tief, &$aus, $leser, $quelle, $appdata): void {
			foreach ($leser->eintraege($baum) as $e) {
				$n = $pfad === '' ? ($e['name'] === $appdata ? 'appdata' : $e['name']) : $pfad . '/' . $e['name'];
				if ($e['baum'] !== null) {
					$tief($e['baum'], $n);
				} elseif ($e['art'] === 'datei') {
					$h = hash_init('xxh128');
					$g = 0;
					foreach ($leser->dateiBloecke($e) as $id) {
						$b = $quelle->holen('d', $id);
						$g += strlen($b);
						hash_update($h, $b);
					}
					$aus[$n] = [$g, $e['mtime'], hash_final($h)];
				}
			}
		};
		$tief($stand['wurzeln']['daten']['baum'], '');
		foreach (['.ncdata', '.ocdata', '.htaccess', 'index.html'] as $n) {
			unset($aus[$n]);
		}
		ksort($aus);
		file_put_contents($a[1], json_encode($aus, JSON_INVALID_UTF8_SUBSTITUTE));
		printf("%d Dateien, %.1f MB\n", count($aus), array_sum(array_column($aus, 0)) / 1048576);
		break;

	case 'wo':
		$stand = Server::get(Staende::class)->lesen($a[0]);
		$leser = Server::get(\OCA\Komplettsicherung\Ablage\BaumLeser::class);
		$e = $leser->finden($stand['wurzeln']['daten']['baum'], explode('/', $a[1])) ?? exit("nicht im Stand\n");
		foreach ($e['baum'] !== null ? [$e['baum']] : $leser->dateiBloecke($e) as $id) {
			$z = $db->executeQuery('SELECT p.name, p.zustand, p.vorgemerkt, b.laenge, b.ab FROM *PREFIX*ks_block b JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id = ?', [$id])->fetch();
			echo $z === false ? 'nirgends' : 'packs/' . substr($z['name'], 0, 2) . '/' . $z['name'] . " zustand $z[zustand] vorgemerkt $z[vorgemerkt] laenge $z[laenge] ab $z[ab]", "\n";
		}
		break;

	case 'amziel':
		$ziel = Server::get(AblageDienst::class)->ablage()->ziel;
		switch ($a[0]) {
			case 'liste':
				foreach ($ziel->auflisten('') as $name => $g) {
					if (str_starts_with($name, $a[1])) {
						echo $name, ' ', $g, "\n";
					}
				}
				break;
			case 'kippen':
				$x = $ziel->lesen($a[1]);
				$wo = (int)($a[2] ?? intdiv(strlen($x), 3));
				$x[$wo] = chr(ord($x[$wo]) ^ 1);
				$ziel->loeschen($a[1]);
				$ziel->schreiben($a[1], $x);
				echo "ein Bit gekippt\n";
				break;
			case 'weg':
				$ziel->loeschen($a[1]);
				echo "gelöscht\n";
				break;
			case 'holen':
				file_put_contents($a[2], $ziel->lesen($a[1]));
				break;
			case 'legen':
				$ziel->schreiben($a[1], (string)file_get_contents($a[2]));
				break;
		}
		break;

	case 'last':
		// Jeder Inhalt ist einmalig und trägt seine Kennung vorn: So lässt sich jede Datei über alle Umzüge verfolgen
		mt_srand(getmypid());
		$heim = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('boris');
		$j = fopen($a[1] . '.' . getmypid(), 'wb');
		$da = [];
		$neu = static function (\OCP\Files\Folder $o) use (&$da, $j): void {
			$id = bin2hex(random_bytes(12));
			$da[$id] = $o->newFile("last-$id.txt", $id . random_bytes(random_int(100, 40000)));
			fwrite($j, json_encode([microtime(true), 'an', $id]) . "\n");
		};
		$wurzel = $heim->newFolder('Last ' . getmypid());
		$ordner = [];
		foreach (range('a', 'z') as $b) {
			$ordner[] = $wurzel->newFolder($b);
		}
		for ($i = 0; $i < 400; $i++) {
			$neu($ordner[$i % 26]);
		}
		touch($a[1] . '.' . getmypid() . '.bereit');
		$bis = microtime(true) + (float)$a[0];
		$ops = [];
		while (microtime(true) < $bis) {
			$id = array_rand($da);
			$f = $da[$id];
			$op = ['neu', 'weg', 'umbenennen', 'verschieben', 'verschieben', 'verschieben', 'ueberschreiben', 'ordner'][mt_rand(0, 7)];
			$ops[$op] = ($ops[$op] ?? 0) + 1;
			switch ($op) {
				case 'neu':
					$neu($ordner[array_rand($ordner)]);
					break;
				case 'weg':
					fwrite($j, json_encode([microtime(true), 'aus', $id]) . "\n");
					$f->delete();
					unset($da[$id]);
					break;
				case 'umbenennen':
					$da[$id] = $f->move($f->getParent()->getPath() . '/' . mt_rand() . '.txt');
					break;
				case 'verschieben':
					$da[$id] = $f->move($ordner[array_rand($ordner)]->getPath() . '/' . mt_rand() . '.txt');
					break;
				case 'ueberschreiben':
					fwrite($j, json_encode([microtime(true), 'aus', $id]) . "\n");
					$n = bin2hex(random_bytes(12));
					$f->putContent($n . random_bytes(random_int(100, 40000)));
					unset($da[$id]);
					$da[$n] = $f;
					fwrite($j, json_encode([microtime(true), 'an', $n]) . "\n");
					break;
				case 'ordner':
					// Ein Ordner mit Inhalt wandert aus dem hinteren in den vorderen Teil und umgekehrt
					$k = array_rand($ordner);
					$drin = array_filter($da, static fn ($d): bool => str_starts_with($d->getPath(), $ordner[$k]->getPath() . '/'));
					$ziel = $wurzel->getPath() . '/' . ['a', 'm', 'zz'][mt_rand(0, 2)] . mt_rand();
					$alt = $ordner[$k]->getPath();
					$ordner[$k] = $ordner[$k]->move($ziel);
					foreach ($drin as $x => $d) {
						$da[$x] = $wurzel->get(substr($ziel, strlen($wurzel->getPath()) + 1) . '/' . basename($d->getPath()));
					}
					break;
			}
		}
		echo json_encode($ops), "\n";
		break;

	case 'lastpruefen':
		$von = $bis = [];
		foreach (glob($a[1] . '.*[0-9]') ?: [] as $f) {
			foreach (file($f) ?: [] as $z) {
				[$t, $w, $id] = json_decode($z, true);
				$w === 'an' ? $von[$id] = $t : $bis[$id] = $t;
			}
		}
		$stand = Server::get(Staende::class)->lesen($a[0]);
		$leser = Server::get(\OCA\Komplettsicherung\Ablage\BaumLeser::class);
		$quelle = Server::get(\OCA\Komplettsicherung\Ablage\BlockQuelle::class);
		$gefunden = [];
		$tief = static function (string $baum, string $pfad) use (&$tief, &$gefunden, $leser, $quelle): void {
			foreach ($leser->eintraege($baum) as $e) {
				if ($e['baum'] !== null) {
					$tief($e['baum'], $pfad . '/' . $e['name']);
				} elseif ($e['art'] === 'datei' && str_contains($pfad, '/Last ') && $e['bloecke'] !== []) {
					$gefunden[substr($quelle->holen('d', $e['bloecke'][0]), 0, 24)][] = $pfad . '/' . $e['name'];
				}
			}
		};
		$tief($stand['wurzeln']['daten']['baum'], '');
		$muss = array_filter(array_keys($von), static fn ($id): bool => $von[$id] < $stand['zeit'] && ($bis[$id] ?? INF) > $stand['beendet']);
		$fehlt = array_values(array_filter($muss, static fn ($id): bool => !isset($gefunden[$id])));
		printf("Dauer %d s, durchgehend vorhanden %d, davon im Stand %d, FEHLT %d, vollständig: %s, Hinweise: %s\n", $stand['beendet'] - $stand['zeit'], count($muss), count($muss) - count($fehlt), count($fehlt),
			$stand['vollstaendig'] ? 'ja' : 'nein', json_encode(array_column($stand['hinweise'], 'zahl', 'code')));
		break;

	case 'cache':
		// Jede Datei unter files/ muss im Dateicache stehen und umgekehrt
		$daten = Server::get(\OCP\IConfig::class)->getSystemValueString('datadirectory');
		$fehlt = $zuviel = $groesse = $n = 0;
		$beispiele = [];
		Server::get(\OCP\IUserManager::class)->callForAllUsers(function ($u) use ($db, $daten, &$fehlt, &$zuviel, &$groesse, &$n, &$beispiele): void {
			$uid = $u->getUID();
			$im = [];
			$r = $db->executeQuery('SELECT f.path, f.size, m.mimetype FROM *PREFIX*filecache f JOIN *PREFIX*storages s ON s.numeric_id = f.storage JOIN *PREFIX*mimetypes m ON m.id = f.mimetype WHERE s.id = ?', ['home::' . $uid]);
			while ($z = $r->fetch()) {
				if (str_starts_with($z['path'], 'files/') && $z['mimetype'] !== 'httpd/unix-directory') {
					$im[$z['path']] = (int)$z['size'];
				}
			}
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$daten/$uid/files", FilesystemIterator::SKIP_DOTS)) as $f) {
				$p = substr($f->getPathname(), strlen("$daten/$uid/"));
				$n++;
				if (!isset($im[$p])) {
					$fehlt++;
					$beispiele[] = "nicht im Cache: $uid/$p";
				} elseif ($im[$p] !== $f->getSize()) {
					$groesse++;
					$beispiele[] = "Größe: $uid/$p";
				}
				unset($im[$p]);
			}
			$zuviel += count($im);
			foreach (array_keys($im) as $p) {
				$beispiele[] = "nicht auf der Platte: $uid/$p";
			}
		});
		echo "Dateien $n, nicht im Cache $fehlt, nur im Cache (Datei fehlt!) $zuviel, andere Größe $groesse\n";
		foreach (array_slice($beispiele, 0, 6) as $b) {
			echo "  $b\n";
		}
		break;

	case 'tag':
		// Größen wie in echten Ablagen: viele kleine, wenige große Dateien. Vier von fünf Änderungen treffen immer dasselbe Fünftel
		$n = (int)$a[0];
		mt_srand(1000 + $n);
		$ort = Server::get(\OCP\IConfig::class)->getSystemValueString('datadirectory') . '/aenne/files/Wochen';
		$merk = "$K/not/wochen-$instanz.json";
		$m = $n === 0 ? ['dateien' => [], 'nr' => 0, 'ziel' => [], 'beginn' => time()] : json_decode((string)file_get_contents($merk), true);
		$schreiben = static function (string $name, ?int $groesse = null) use (&$m, $ort): int {
			$groesse ??= (int)min(60e6, 100e3 * exp(2 * sqrt(-2 * log(max(1e-9, mt_rand() / mt_getrandmax()))) * cos(2 * M_PI * mt_rand() / mt_getrandmax())));
			@mkdir(dirname("$ort/$name"), 0755, true);
			file_put_contents("$ort/$name", random_bytes(max(1, $groesse)));
			$m['dateien'][$name] = $groesse;
			return $groesse;
		};
		$neu = static function () use (&$m, $schreiben): int {
			$m['nr']++;
			return $schreiben(($m['nr'] % 40) . '/' . $m['nr'] . '.bin');
		};
		$soll = (int)$a[1] * 1e6 * ($n === 0 ? 1 : (int)$a[2] / 1000);
		for ($ist = 0; $ist < $soll;) {
			$wurf = mt_rand(0, 99);
			$namen = array_keys($m['dateien']);
			if ($n === 0 || $wurf < 30) {
				$ist += $neu();
				continue;
			}
			$f = $namen[mt_rand(0, 4) > 0 ? mt_rand(0, intdiv(count($namen), 5)) : array_rand($namen)];
			$ist += $m['dateien'][$f];
			if ($wurf < 75) {
				$schreiben($f, (int)($m['dateien'][$f] * mt_rand(95, 106) / 100));
			} else {
				unlink("$ort/$f");
				unset($m['dateien'][$f]);
			}
		}
		$uhr = new class($m['beginn'] + $n * 86400 - time()) extends \OC\AppFramework\Utility\TimeFactory {
			public function __construct(
				private int $vor,
			) {
				parent::__construct();
			}
			public function getTime(): int {
				return time() + $this->vor;
			}
			public function now(): \DateTimeImmutable {
				return new \DateTimeImmutable('@' . $this->getTime());
			}
		};
		\OC::$server->registerService(\OCP\AppFramework\Utility\ITimeFactory::class, static fn () => $uhr);
		$dienst = Server::get(\OCA\Komplettsicherung\Lauf\Laufdienst::class);
		$id = $dienst->sichern('occ');
		$t = microtime(true);
		$dienst->weiter(new Zeitbudget(null));
		$l = Server::get(\OCA\Komplettsicherung\Lauf\Laufablage::class)->lesen($id);
		$ziel = [];
		foreach (Server::get(AblageDienst::class)->ablage()->ziel->auflisten('') as $name => $g) {
			$ziel[$name] = $g;
		}
		$summe = static fn (array $x, string $o): float => array_sum(array_filter($x, static fn ($k): bool => str_starts_with($k, $o), ARRAY_FILTER_USE_KEY)) / 1e6;
		$dazu = array_diff_key($ziel, $m['ziel']);
		$weg = array_diff_key($m['ziel'], $ziel);
		$m['ziel'] = $ziel;
		file_put_contents($merk, json_encode($m));
		// Marke: in der letzten Epoche gebraucht oder danach geschrieben
		$epoche = (int)$zahl("SELECT configvalue FROM *PREFIX*appconfig WHERE appid = 'komplettsicherung' AND configkey = 'gc_epoche'");
		echo json_encode(['tag' => $n, 'zustand' => $l['zustand'], 'fehler' => $l['fehler'], 'pruefung' => $l['ergebnis']['pruefung_fehler'] ?? null, 'hinweise' => $l['ergebnis']['hinweise'] ?? [], 's' => round(microtime(true) - $t, 1),
			'bestand' => round(array_sum($m['dateien']) / 1e6), 'geaendert' => round($ist / 1e6, 1), 'staende' => count(preg_grep('/^staende/', array_keys($ziel)) ?: []),
			'packs' => round($summe($ziel, 'packs/'), 1), 'rest' => round($summe($ziel, 'index/') + $summe($ziel, 'staende/') + $summe($ziel, 'loeschen/'), 2),
			'gebraucht' => round((float)$zahl("SELECT coalesce(sum(laenge),0) FROM *PREFIX*ks_block WHERE marke >= $epoche") / 1e6, 1), 'neu' => round($summe($dazu, ''), 1), 'weg' => round($summe($weg, ''), 1), 'weg_zahl' => count($weg),
			'umgepackt' => round(($l['ergebnis']['pruefung']['aufraeumen']['umpacken']['bytes'] ?? 0) / 1e6, 1), 'gc' => $l['ergebnis']['pruefung']['aufraeumen']['epoche'] ?? 0]), "\n";
		break;

	case 'bericht':
		$l = Server::get(\OCA\Komplettsicherung\Lauf\Laufablage::class)->letzte(1)[0] ?? exit("kein Lauf\n");
		$e = $l['ergebnis'];
		$p = $e['pruefung'] ?? [];
		$auf = $p['aufraeumen'] ?? [];
		$n = $b = $st = 0;
		foreach (Server::get(AblageDienst::class)->ablage()->ziel->auflisten('') as $name => $g) {
			[$n, $b, $st] = [$n + (str_starts_with($name, 'packs/') ? 1 : 0), $b + $g, $st + (str_starts_with($name, 'staende/') ? 1 : 0)];
		}
		echo json_encode(['zustand' => $l['zustand'], 'fehler' => $l['fehler'], 'von' => $l['ausloeser'], 'stand' => $e['stand'] ?? null, 'ganz' => $e['vollstaendig'] ?? null, 'genau' => $e['db_genau'] ?? null, 'voll' => $e['voll'] ?? null,
			'pruefung_fehler' => $e['pruefung_fehler'] ?? null, 'hinweise' => $e['hinweise'] ?? [], 'dateien' => $e['zaehler']['dateien'] ?? 0, 'gelesen' => $e['zaehler']['gelesen'] ?? 0, 'neu_mb' => round(($e['neu_bytes'] ?? 0) / 1e6, 1),
			'staende' => $st, 'packs' => $n, 'ziel_mb' => round($b / 1e6, 1), 'gc' => isset($auf['epoche']) ? 1 : 0, 'st_weg' => $auf['geloescht'] ?? 0, 'packs_weg' => $auf['packs_geloescht'] ?? 0, 'vorgemerkt' => $auf['vorgemerkt'] ?? 0,
			'umgepackt_mb' => round(($auf['umpacken']['bytes'] ?? 0) / 1e6, 1), 'gelesen_packs' => $p['lesen']['gelesen'] ?? 0, 'probe' => $p['probe']['verglichen'] ?? 0], JSON_UNESCAPED_UNICODE), "\n";
		break;

	case 'lage':
		$l = $db->executeQuery('SELECT * FROM *PREFIX*ks_lauf ORDER BY id DESC LIMIT 1')->fetch() ?: [];
		unset($l['daten']);
		echo json_encode($l, JSON_UNESCAPED_UNICODE), "\nPacks ", $zahl('SELECT count(*) FROM *PREFIX*ks_lauf_pack'), ', Bytes ', $zahl('SELECT sum(groesse) FROM *PREFIX*ks_lauf_pack'),
		', vorgemerkt ', $zahl('SELECT count(*) FROM *PREFIX*ks_lauf_pack WHERE vorgemerkt > 0'), ', defekt ', $zahl('SELECT count(*) FROM *PREFIX*ks_lauf_pack WHERE zustand <> 0'), ', Blöcke ', $zahl('SELECT count(*) FROM *PREFIX*ks_block'), "\n";
		break;
}
