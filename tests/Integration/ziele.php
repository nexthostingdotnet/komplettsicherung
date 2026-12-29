<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * Speicherziele gegen echte Server (ziele-server.sh). Läuft als Nutzer der Instanz, ruft die Treiber über ZielFabrik auf:
 *   php ziele.php <instanz-ordner> [ziel …]      Ziele siehe ziele() unten, ohne Angabe alle samt „sonderfaelle“
 *   php ziele.php <instanz-ordner> --getrennt <ziel>   der Server beendet die Verbindung mitten im Schreiben (getrennt.sh)
 * Gibt je Prüfung eine Zeile aus und endet mit 1, wenn eine scheitert. Zugangsdaten erscheinen nie.
 */

use OCA\Komplettsicherung\Ziel\RaeumtReste;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielpruefung;

const MIB = 1048576;
$web = rtrim($argv[1] ?? '', '/') . '/web';
$zugang = json_decode((string)file_get_contents('/srv/nc-dev/ziele-server/lauf/zugang.json'), true, flags: JSON_THROW_ON_ERROR);
$nc = json_decode((string)@file_get_contents('/srv/nc-dev/ziele-server/nc-ziel.json'), true) ?: [];
$_SERVER['argv'] = [$argv[0]];
require $web . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('komplettsicherung');
// Nextclouds eigene Behandlung gäbe eine HTML-Seite aus und endete mit 0
set_exception_handler(static function (\Throwable $e): never {
	echo 'FEHLER unerwartet: ', $e::class, ' ', $e->getMessage(), ' (', basename($e->getFile()), ':', $e->getLine(), ")\n";
	exit(1);
});
$fabrik = \OCP\Server::get(ZielFabrik::class);

/** @return array<string, array{art: string, gut: array<string, mixed>, voll: array<string, mixed>|null, falsch: array<string, mixed>}> */
function ziele(array $z, array $nc, ZielFabrik $fabrik): array {
	$konto = ['nutzer' => $z['nutzer'], 'passwort' => $z['passwort'], 'eigenes_netz' => true];
	$falsch = ['passwort' => 'falsch-falsch'];
	$sftp = $konto + ['server' => 'localhost', 'port' => 2222];
	$sftp['host_schluessel'] = $fabrik->hostSchluessel('localhost', 2222, true)['schluessel'];
	$ftp = $konto + ['server' => 'localhost'];
	$s3 = ['endpunkt' => 'https://localhost:8443', 'region' => 'garage', 'bucket' => 'eimer', 'ordner' => 'nc', 'schluessel_id' => $z['s3_id'], 'geheimer_schluessel' => $z['s3_geheim'], 'eigenes_netz' => true];
	$dav = $konto + ['adresse' => 'https://localhost:8443/dav', 'ordner' => 'nc'];
	$smb = $konto + ['server' => '127.0.0.50', 'freigabe' => 'daten', 'ordner' => 'nc-smb'];
	$l = $z['ordner'];
	$aus = [
		's3' => ['art' => 's3', 'gut' => $s3, 'voll' => ['bucket' => 'klein'], 'falsch' => ['geheimer_schluessel' => str_repeat('a', 64)]],
		's3-host' => ['art' => 's3', 'gut' => ['endpunkt' => 'http://localhost:3900', 'ohne_tls' => true, 'pfadstil' => false, 'bucket' => 'eimer2', 'ordner' => ''] + $s3, 'voll' => ['bucket' => 'klein'], 'falsch' => ['geheimer_schluessel' => str_repeat('a', 64)]],
		'webdav' => ['art' => 'webdav', 'gut' => $dav, 'voll' => ['adresse' => 'https://localhost:8443/voll'], 'falsch' => $falsch],
		'sftp' => ['art' => 'sftp', 'gut' => ['ordner' => 'nc sftp/tief'] + $sftp, 'voll' => ['ordner' => 'voll/sftp'], 'falsch' => $falsch],
		'sftp-schluessel' => ['art' => 'sftp', 'gut' => ['anmeldung' => 'schluessel', 'privater_schluessel' => $z['schluessel'], 'kennwort' => $z['kennwort'], 'ordner' => $l . '/konto/absolut'] + $sftp, 'voll' => null, 'falsch' => ['nutzer' => 'gibtsnicht']],
		'ftp-vsftpd' => ['art' => 'ftp', 'gut' => ['port' => 2121, 'ordner' => 'nc ftp/tief'] + $ftp, 'voll' => ['ordner' => 'voll/ftp'], 'falsch' => $falsch],
		'ftp-implizit' => ['art' => 'ftp', 'gut' => ['port' => 2990, 'verschluesselung' => 'implizit', 'ordner' => $l . '/konto/absolut-ftp'] + $ftp, 'voll' => null, 'falsch' => $falsch],
		'ftp-offen' => ['art' => 'ftp', 'gut' => ['port' => 2122, 'verschluesselung' => 'keine', 'ohne_tls' => true, 'ordner' => 'nc-offen'] + $ftp, 'voll' => null, 'falsch' => $falsch],
		'ftp-proftpd' => ['art' => 'ftp', 'gut' => ['port' => 2131, 'ordner' => 'nc-pro'] + $ftp, 'voll' => ['ordner' => 'voll/pro'], 'falsch' => $falsch],
		'ftp-ohne-ersetzen' => ['art' => 'ftp', 'gut' => ['port' => 2133, 'ordner' => 'nc-fest'] + $ftp, 'voll' => null, 'falsch' => $falsch],
		'smb' => ['art' => 'smb', 'gut' => $smb, 'voll' => ['freigabe' => 'voll', 'ordner' => ''], 'falsch' => $falsch],
		'ordner' => ['art' => 'ordner', 'gut' => ['pfad' => $l . '/ordner'], 'voll' => ['pfad' => $l . '/voll/ordner'], 'falsch' => []],
	];
	if ($nc !== []) {
		$aus['nextcloud'] = ['art' => 'webdav', 'gut' => ['adresse' => $nc['adresse'], 'nutzer' => $nc['nutzer'], 'passwort' => $nc['passwort'], 'ohne_tls' => true, 'eigenes_netz' => true, 'ordner' => 'Meine Sicherung'],
			'voll' => ['adresse' => $nc['adresse_voll'], 'nutzer' => $nc['nutzer_voll']], 'falsch' => $falsch];
	}
	return $aus;
}

$fehler = 0;
$ziel = '';
function pruefe(bool $gut, string $was, string $dazu = ''): void {
	global $fehler, $ziel;
	$fehler += $gut ? 0 : 1;
	printf("%-6s %-18s %s%s\n", $gut ? 'ok' : 'FEHLER', $ziel, $was, $dazu === '' ? '' : ' – ' . $dazu);
}

/** Erwarteter Fehler: Code stimmt, und kein Geheimnis steht im Text. */
function erwarte(string $code, string $was, callable $tun): string {
	global $zugang, $nc;
	try {
		$tun();
	} catch (ZielFehler $e) {
		$dicht = $e->getPrevious() === null;
		foreach ([$zugang['passwort'], $zugang['s3_geheim'], $zugang['lesen_geheim'], $zugang['kennwort'], $nc['passwort'] ?? 'falsch-falsch', 'falsch-falsch'] as $geheim) {
			$dicht = $dicht && !str_contains((string)$e, $geheim) && !str_contains($e->serverText(), base64_encode($geheim));
		}
		pruefe($e->getMessage() === $code && $dicht, $was, $e->getMessage() . ': ' . $e->serverText() . ($dicht ? '' : ' [GEHEIMNIS IM FEHLER]'));
		return $e->serverText();
	}
	pruefe(false, $was, 'kein Fehler gemeldet');
	return '';
}

/** @return array<string, int> */
function liste(Speicherziel $s, string $ordner = ''): array {
	$aus = iterator_to_array($s->auflisten($ordner));
	ksort($aus);
	return $aus;
}

$alle = ziele($zugang, $nc, $fabrik);
$auswahl = array_slice($argv, 2);

// Kindprozess für die Abbruchtests: eine große Datei schreiben und dabei von außen beendet werden
if (($auswahl[0] ?? '') === '--schreiber') {
	$s = $fabrik->entwurf($alle[$auswahl[1]]['art'], $alle[$auswahl[1]]['gut']);
	$s->groesse('abbruch/datei');
	$inhalt = str_repeat(random_bytes(MIB), 128);
	echo "los\n";
	$s->schreiben('abbruch/datei', $inhalt);
	echo "fertig\n";
	exit(0);
}

// Der Server beendet die Sitzung mitten im Schreiben (getrennt.sh tut das, sobald „los“ erscheint)
if (($auswahl[0] ?? '') === '--getrennt') {
	$ziel = $auswahl[1];
	$s = $fabrik->entwurf($alle[$ziel]['art'], $alle[$ziel]['gut']);
	foreach (liste($s, 'trennung') as $name => $_) {
		$s->loeschen((string)$name);
	}
	$s->schreiben('trennung/vorher', 'x');
	$inhalt = str_repeat(random_bytes(MIB), 160);
	echo "los\n";
	erwarte(ZielFehler::VERBINDUNG, 'Server trennt mitten im Schreiben', static fn () => $s->schreiben('trennung/gross', $inhalt));
	usleep(1500000);
	$s->schreiben('trennung/nachher', 'y');
	pruefe(liste($s, 'trennung') === ['trennung/nachher' => 1, 'trennung/vorher' => 1], 'danach geht es mit derselben Verbindung weiter, nichts Halbes');
	$s->loeschen('trennung/vorher');
	$s->loeschen('trennung/nachher');
	exit($fehler === 0 ? 0 : 1);
}

if ($auswahl === [] || $auswahl === ['sonderfaelle']) {
	$ziel = 'sonderfaelle';
	$schreibe = static fn (string $name, array $anders): \Closure => static function () use ($fabrik, $alle, $name, $anders): void {
		$fabrik->entwurf($alle[$name]['art'], $anders + $alle[$name]['gut'])->schreiben('sonder/x', 'x');
	};
	$schreibe('smb', ['server' => '127.0.0.51'])();
	$smb = $fabrik->entwurf('smb', ['server' => '127.0.0.51'] + $alle['smb']['gut']);
	pruefe($smb->lesen('sonder/x') === 'x', 'SMB ohne Verschlüsselung: signiert geht es weiter');
	$smb->loeschen('sonder/x');
	$text = erwarte(ZielFehler::EINSTELLUNG, 'SMB macht aus der Anmeldung einen Gast ohne Signatur', $schreibe('smb', ['server' => '127.0.0.51', 'nutzer' => 'gibtsnicht']));
	pruefe(str_contains($text, 'only as a guest'), 'Text nennt den Gast');
	foreach (['webdav' => ['adresse' => 'https://localhost:8444/dav'], 's3' => ['endpunkt' => 'https://localhost:8444'], 'ftp-proftpd' => ['port' => 2132]] as $name => $anders) {
		$text = erwarte(ZielFehler::VERBINDUNG, 'abgelaufenes Zertifikat ' . $name, $schreibe($name, $anders));
		pruefe(str_contains($text, 'expired'), 'Text nennt den Ablauf');
	}
	$text = erwarte(ZielFehler::EINSTELLUNG, 'geänderter Host-Schlüssel', $schreibe('sftp', ['port' => 2223]));
	pruefe(str_contains($text, 'host key') && str_contains($text, $fabrik->hostSchluessel('localhost', 2223, true)['fingerabdruck']), 'Text nennt den neuen Fingerabdruck');
	erwarte(ZielFehler::EINSTELLUNG, 'falsches Kennwort des Schlüssels', $schreibe('sftp-schluessel', ['kennwort' => 'x']));
	erwarte(ZielFehler::EINSTELLUNG, 'unlesbarer Schlüssel', $schreibe('sftp-schluessel', ['privater_schluessel' => 'abc']));
	erwarte(ZielFehler::ANMELDUNG, 'S3: unbekannte Kennung', $schreibe('s3', ['schluessel_id' => 'GK' . str_repeat('0', 24)]));
	erwarte(ZielFehler::EINSTELLUNG, 'S3: Bucket fehlt', $schreibe('s3', ['bucket' => 'gibtsnicht']));
	erwarte(ZielFehler::EINSTELLUNG, 'S3: falsche Region', $schreibe('s3', ['region' => 'mars-1']));
	erwarte(ZielFehler::RECHTE, 'S3: Schlüssel darf nur lesen', $schreibe('s3', ['schluessel_id' => $zugang['lesen_id'], 'geheimer_schluessel' => $zugang['lesen_geheim']]));
	erwarte(ZielFehler::EINSTELLUNG, 'WebDAV: Umleitung auf anderen Rechner', $schreibe('webdav', ['adresse' => 'https://localhost:8443/umleitung']));
	erwarte(ZielFehler::EINSTELLUNG, 'WebDAV: Adresse gibt es nicht', $schreibe('webdav', ['adresse' => 'https://localhost:8443/dav/gibtsnicht/x', 'ordner' => 'y']));
	erwarte(ZielFehler::EINSTELLUNG, 'FTPS verlangt, Server kann es nicht', $schreibe('ftp-vsftpd', ['port' => 2122]));
	erwarte(ZielFehler::ANMELDUNG, 'FTP offen, Server verlangt TLS', $schreibe('ftp-offen', ['port' => 2121]));
	erwarte(ZielFehler::RECHTE, 'FTP: Ordner ohne Schreibrecht', $schreibe('ftp-vsftpd', ['ordner' => '/etc/nh']));
	erwarte(ZielFehler::RECHTE, 'SFTP: Ordner ohne Schreibrecht', $schreibe('sftp', ['ordner' => '/etc/nh']));
	erwarte(ZielFehler::EINSTELLUNG, 'SMB: Freigabe fehlt', $schreibe('smb', ['freigabe' => 'gibtsnicht']));
	erwarte(ZielFehler::RECHTE, 'SMB: Freigabe nur lesbar', $schreibe('smb', ['freigabe' => 'lesen']));
	$sftp = new \OCA\Komplettsicherung\Ziel\BegrenztesSftp('127.0.0.1', 2222, 10);
	$sftp->login($zugang['nutzer'], $zugang['passwort']);
	pruefe(count($sftp->auflisten('.') ?: []) > 2, 'SFTP: Auflisten unter der Grenze');
	erwarte(ZielFehler::SERVER, 'SFTP: Auflisten über der Grenze', static fn () => $sftp->auflisten('.', 50));
	erwarte(ZielFehler::VERBINDUNG, 'Port zu', $schreibe('sftp', ['port' => 2299]));
	erwarte(ZielFehler::VERBINDUNG, 'Port zu', $schreibe('ftp-vsftpd', ['port' => 2299]));
	erwarte(ZielFehler::VERBINDUNG, 'Server antwortet nicht', $schreibe('smb', ['server' => '127.0.0.59']));
	erwarte(ZielFehler::VERBINDUNG, 'Name gibt es nicht', $schreibe('webdav', ['adresse' => 'https://gibt-es-nicht.invalid/dav']));

	// Speichern mit echter Verschlüsselung und Konfiguration
	$fabrik->speichern('sftp', $alle['sftp']['gut']);
	$stand = $fabrik->gespeichert();
	pruefe(!str_contains(serialize($stand), $zugang['passwort']) && $stand['gesetzt']['passwort'] === true, 'gespeicherter Stand ohne Geheimnis');
	pruefe(!str_contains(\OCP\Server::get(\OCP\IAppConfig::class)->getValueString('komplettsicherung', 'speicherziel', lazy: true), $zugang['passwort']), 'Konfiguration verschlüsselt');
	$fabrik->oeffnen()->schreiben('sonder/y', 'y');
	$fabrik->oeffnen()->loeschen('sonder/y');
	pruefe(true, 'gespeichertes Ziel öffnen und benutzen', $stand['fingerabdruck']);
	$fabrik->entwurf('sftp', ['passwort' => ''] + $alle['sftp']['gut'])->platz();
	pruefe(true, 'leeres Passwort behält das gespeicherte');
	pruefe(!$fabrik->hostSchluessel('localhost', 2222, true)['geaendert'], 'Host-Schlüssel unverändert erkannt');
	$fabrik->vergessen();
	pruefe($fabrik->gespeichert() === null, 'vergessen');
}

foreach ($auswahl === [] ? array_keys($alle) : array_diff($auswahl, ['sonderfaelle']) as $ziel) {
	['art' => $art, 'gut' => $gut, 'voll' => $voll, 'falsch' => $falsch] = $alle[$ziel];
	$s = $fabrik->entwurf($art, $gut);
	try {
		$ergebnis = \OCP\Server::get(Zielpruefung::class)->pruefen($s, true);
		foreach ($ergebnis['schritte'] as $schritt) {
			if ($schritt['ergebnis'] !== 'gut') {
				pruefe(false, 'Probe: ' . $schritt['schritt'], $schritt['ergebnis'] . ' ' . $schritt['code'] . ' ' . $schritt['server']);
			}
		}
		pruefe($ergebnis['gut'], 'Probe mit 17 MiB, alle Schritte');

		$inhalt = random_bytes(16 * MIB);
		gc_collect_cycles();
		$vorher = memory_get_usage();
		memory_reset_peak_usage();
		$t = (hrtime(true) / 1e9);
		$s->schreiben('packs/ab/gross', $inhalt);
		$schreiben = (hrtime(true) / 1e9) - $t;
		$ramS = (memory_get_peak_usage() - $vorher) / MIB;
		memory_reset_peak_usage();
		$t = (hrtime(true) / 1e9);
		$gelesen = $s->lesen('packs/ab/gross');
		$ramL = (memory_get_peak_usage() - $vorher) / MIB;
		pruefe($gelesen === $inhalt, '16 MiB schreiben und lesen', sprintf('%.1f s / %.1f s, zusätzlicher RAM %.0f / %.0f MiB', $schreiben, (hrtime(true) / 1e9) - $t, $ramS, $ramL));
		pruefe($ramS <= 34 && $ramL <= 34, 'RAM höchstens doppelte Dateigröße');
		unset($gelesen);
		$teil = true;
		foreach ([[0, 1], [5 * MIB + 3, 100000], [16 * MIB - 48, 48], [0, 16 * MIB]] as [$ab, $laenge]) {
			$teil = $teil && $s->lesenTeil('packs/ab/gross', $ab, $laenge) === substr($inhalt, $ab, $laenge);
		}
		pruefe($teil, 'Teile lesen (Anfang, Mitte, Ende, alles)');
		pruefe($s->groesse('packs/ab/gross') === 16 * MIB && $s->groesse('packs/ab/fehlt') === null && $s->groesse('fehlt/ganz') === null, 'Größe, fehlende Datei');
		erwarte(ZielFehler::FEHLT, 'Lesen über das Ende hinaus', static fn () => $s->lesenTeil('packs/ab/gross', 16 * MIB - 10, 20));
		erwarte(ZielFehler::FEHLT, 'fehlende Datei lesen', static fn () => $s->lesen('packs/ab/fehlt'));
		erwarte(ZielFehler::FEHLT, 'fehlende Datei teilweise lesen', static fn () => $s->lesenTeil('packs/ab/fehlt', 0, 5));
		$s->loeschen('packs/ab/fehlt');
		$s->schreiben('leer', '');
		pruefe($s->lesen('leer') === '' && $s->groesse('leer') === 0, 'leere Datei');
		$s->loeschen('leer');
		pruefe(liste($s, 'gibtsnicht') === [], 'fehlenden Ordner auflisten');

		$t = (hrtime(true) / 1e9);
		// Eine Test-Nextcloud ohne OPcache braucht über eine Sekunde je Datei
		$anzahl = $ziel === 'nextcloud' ? 150 : 3000;
		// FTPS baut je Aufruf eine neue Verbindung auf: dort über den offenen Zugang zum selben Ordner anlegen
		$anlegen = str_starts_with($ziel, 'ftp') ? $fabrik->entwurf('ftp', ['ordner' => $gut['ordner']] + $alle['ftp-offen']['gut']) : $s;
		for ($i = 0; $i < $anzahl; $i++) {
			$anlegen->schreiben(sprintf('viele/%02x/%04d', $i % 3, $i), (string)$i);
		}
		$schreiben = (hrtime(true) / 1e9) - $t;
		$t = (hrtime(true) / 1e9);
		$l = liste($s, 'viele');
		$soll = [];
		for ($i = 0; $i < $anzahl; $i++) {
			$soll[sprintf('viele/%02x/%04d', $i % 3, $i)] = strlen((string)$i);
		}
		ksort($soll);
		pruefe($l === $soll, number_format($anzahl, 0, ',', '.') . ' Dateien auflisten', sprintf('schreiben %.0f s, auflisten %.2f s', $schreiben, (hrtime(true) / 1e9) - $t));

		// Abbruch mitten im Schreiben: Prozess hart beenden, einmal ohne und einmal mit vorhandener Datei
		foreach ([null, 'alter Inhalt'] as $alt) {
			if ($alt !== null) {
				$s->schreiben('abbruch/datei', $alt);
			}
			$mitten = 0;
			foreach ([20, 60, 120, 200] as $ms) {
				$p = proc_open([PHP_BINARY, __FILE__, $argv[1], '--schreiber', $ziel], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $rohr);
				fgets($rohr[1]);
				usleep($ms * 1000);
				proc_terminate($p, 9);
				$fertig = str_contains((string)stream_get_contents($rohr[1]), 'fertig');
				proc_close($p);
				usleep(300000);
				$l = liste($s, 'abbruch');
				// erlaubt sind nur: der alte Stand oder die ganze neue Datei (Abbruch erst nach dem Umbenennen)
				if ($l === ['abbruch/datei' => 128 * MIB]) {
					$alt === null ? $s->loeschen('abbruch/datei') : $s->schreiben('abbruch/datei', $alt);
				} elseif ($l !== ($alt === null ? [] : ['abbruch/datei' => strlen($alt)])) {
					$mitten = -99;
				} elseif (!$fertig) {
					$mitten++;
				}
			}
			pruefe($mitten > 0 && ($alt === null || $s->lesen('abbruch/datei') === $alt), 'Abbruch mitten im Schreiben, ' . ($alt === null ? 'neue Datei' : 'vorhandene Datei bleibt'), $mitten . ' von 4 mittendrin');
		}
		if ($s instanceof RaeumtReste) {
			usleep(1100000);
			$zahl = $s->resteLoeschen(0);
			pruefe($s->resteLoeschen(0) === 0, 'Reste wegräumen', $zahl . ' gelöscht');
		}

		foreach (['viele', 'packs', 'abbruch'] as $ordner) {
			foreach (liste($s, $ordner) as $name => $_) {
				$anlegen->loeschen((string)$name);
			}
		}
		pruefe(liste($s) === [], 'alles gelöscht');
		$s->schliessen();

		if ($falsch !== []) {
			erwarte(ZielFehler::ANMELDUNG, 'falsche Anmeldung', static fn () => $fabrik->entwurf($art, $falsch + $gut)->schreiben('x', 'x'));
			erwarte(ZielFehler::EINSTELLUNG, 'eigenes Netz ohne Schalter', static fn () => $fabrik->entwurf($art, ['eigenes_netz' => false] + $gut)->schreiben('x', 'x'));
		}
		if ($voll !== null) {
			// Mehrere Ziele teilen sich die kleine Platte
			$sperre = fopen(sys_get_temp_dir() . '/nh-ziele-voll', 'c');
			flock($sperre, LOCK_EX);
			$v = $fabrik->entwurf($art, $voll + $gut);
			$v->schreiben('packs/eins', random_bytes(17 * MIB));
			erwarte(ZielFehler::VOLL, 'Speicher voll', static fn () => $v->schreiben('packs/zwei', random_bytes(17 * MIB)));
			pruefe(liste($v) === ['packs/eins' => 17 * MIB], 'nach „voll“ nur die erste Datei');
			$v->loeschen('packs/eins');
			$v->schreiben('packs/zwei', 'geht wieder');
			$v->loeschen('packs/zwei');
			pruefe($v->platz()['belegt'] === null || $v->platz()['gesamt'] > 0, 'Platz', json_encode($v->platz()) ?: '');
		}
	} catch (ZielFehler $e) {
		pruefe(false, 'unerwartet abgebrochen (Zeile ' . $e->getTrace()[0]['line'] . ')', $e->getMessage() . ': ' . $e->serverText());
	}
}
echo $fehler === 0 ? "alles gut\n" : $fehler . " Fehler\n";
exit($fehler === 0 ? 0 : 1);
