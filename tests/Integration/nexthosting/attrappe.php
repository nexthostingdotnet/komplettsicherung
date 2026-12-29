<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Attrappe von nexthosting.net samt kleinem S3-Speicher, nur für durchlauf.sh:  php -S 127.0.0.1:8198 attrappe.php
// Bildet Endpunkte und Fehler aus SCHNITTSTELLE-komplettsicherung.md nach. Grenzen je IP und die Kasse fehlen.
//   POST /_steuern                     Zustand teilweise überschreiben (JSON, rekursiv), liefert den ganzen Zustand
//   GET  /nextcloud-verbinden/<nr>     Browserseite;  …/ja stimmt zu und leitet zur Nextcloud
//   /s3/<bereich>/<name>               PUT GET HEAD DELETE, Auflisten; prüft nur, ob der Schlüssel zum Bereich gehört

$ordner = getenv('NH_ATTRAPPE_DIR') ?: '';
if ($ordner === '' || !is_dir($ordner)) {
	http_response_code(500);
	exit('NH_ATTRAPPE_DIR fehlt');
}
$pfad = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
$methode = (string)$_SERVER['REQUEST_METHOD'];
$koerper = (string)file_get_contents('php://input');
$datei = fopen($ordner . '/zustand.json', 'c+');
flock($datei, LOCK_EX);
$z = json_decode((string)stream_get_contents($datei), true) ?: [];
$z += ['kopplungen' => [], 'verbindungen' => [], 'schluessel' => [], 'stoerung' => [], 'stand' => [], 'aufrufe' => [], 'geheim' => [], 'nr' => 0, 'konto' => 'er…@beispiel.de'];

function sichern(): void {
	global $datei, $z;
	ftruncate($datei, 0);
	rewind($datei);
	fwrite($datei, (string)json_encode($z));
	fflush($datei);
	flock($datei, LOCK_UN);
}
/** @param array<string, mixed> $daten */
function antwort(int $status, array $daten, array $kopf = []): never {
	sichern();
	http_response_code($status);
	header('Content-Type: application/json');
	foreach ($kopf as $k) {
		header($k);
	}
	echo json_encode($daten, JSON_UNESCAPED_SLASHES);
	exit;
}
function fehler(int $status, string $code, ?int $warten = null): never {
	antwort($status, ['ok' => false, 'fehler' => $code, 'text' => 'Text der Attrappe'], $warten === null ? [] : ['Retry-After: ' . $warten]);
}
function geheim(string $wert): string {
	global $z;
	$z['geheim'][] = $wert;
	return $wert;
}
function zufall(): string {
	return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}
/** @return array<string, mixed> */
function zugang(string $bereich): array {
	global $z;
	foreach ($z['schluessel'] as $alt => $b) {
		if ($b === $bereich) {
			unset($z['schluessel'][$alt]);
		}
	}
	$id = 'AK' . bin2hex(random_bytes(8));
	$z['schluessel'][$id] = $bereich;
	return ['endpunkt' => 'http://' . $_SERVER['HTTP_HOST'] . '/s3', 'region' => 'eu-central', 'pfad_stil' => true, 'bereich' => $bereich, 'access_key' => $id, 'secret_key' => geheim(bin2hex(random_bytes(20)))];
}

if ($pfad === '/_steuern') {
	$z = array_replace_recursive($z, json_decode($koerper, true) ?: []);
	antwort(200, $z);
}

if (preg_match('~\A/nextcloud-verbinden/([0-9a-f]{32})(/ja)?\z~', $pfad, $t) === 1) {
	$k = &$z['kopplungen'][$t[1]];
	if (!isset($k['rueck'])) {
		fehler(404, 'kopplung_unbekannt');
	}
	if (!isset($t[2])) {
		antwort(200, ['seite' => 'Zustimmen']);
	}
	$code = geheim(zufall());
	$k['code'] = $code;
	$k['code_bis'] = time() + 300;
	$k['bereich'] = (string)($_GET['bereich'] ?? '');
	sichern();
	http_response_code(302);
	header('Location: ' . $k['rueck'] . (str_contains($k['rueck'], '?') ? '&' : '?') . http_build_query(['code' => $code, 'state' => $k['state']]));
	exit;
}

if (str_starts_with($pfad, '/nextcloud-sicherung/')) {
	$weg = substr($pfad, 21);
	$in = json_decode($koerper, true) ?: [];
	$z['aufrufe'][] = $methode . ' ' . $weg;
	$stoerung = (string)($z['stoerung'][$weg] ?? '');
	if ($weg === 'abholen' && isset($in['pruefwert'])) {
		geheim((string)$in['pruefwert']);
	}
	switch ($stoerung) {
		case '429': fehler(429, 'zu_oft', 77);
			// no break
		case '429html': sichern();
			http_response_code(429);
			header('Retry-After: 5');
			exit('<html>Too Many Requests</html>');
		case '503': fehler(503, 'speicher_nicht_erreichbar', 1);
			// no break
		case '500': fehler(500, 'intern');
			// no break
		case 'ausgeschaltet': fehler(503, 'ausgeschaltet', 30);
			// no break
		case 'kaputt': sichern();
			exit('{"ok":true,"token":"nhs_');
		case 'umleitung': sichern();
			http_response_code(302);
			header('Location: http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/_umgeleitet');
			exit;
		case 'riesig':
			sichern();
			header('Content-Type: application/json');
			echo '{"ok":true,"x":"';
			for ($i = 0; $i < 2000 && !connection_aborted(); $i++) {
				echo str_repeat('a', 65536);
				flush();
			}
			file_put_contents($ordner . '/riesig', (string)$i);
			exit('"}');
	}
	if ($weg === 'anfrage') {
		if (preg_match('~\Ahttps?://[^\s?#]+/apps/komplettsicherung/nexthosting/zurueck\z~', (string)($in['rueckadresse'] ?? '')) !== 1) {
			fehler(422, 'rueckadresse');
		}
		if (($in['methode'] ?? '') !== 'S256' || preg_match('/\A[A-Za-z0-9_-]{43}\z/', (string)($in['pruefsumme'] ?? '')) !== 1 || preg_match('/\A[A-Za-z0-9._~-]{16,200}\z/', (string)($in['state'] ?? '')) !== 1) {
			fehler(422, 'eingabe');
		}
		$nr = bin2hex(random_bytes(16));
		$z['kopplungen'][$nr] = ['rueck' => $in['rueckadresse'], 'summe' => $in['pruefsumme'], 'state' => geheim((string)$in['state']), 'name' => $in['name'] ?? '', 'groesse' => $in['groesse_bytes'] ?? null, 'sprache' => $in['sprache'] ?? '', 'benutzt' => false];
		antwort(201, ['ok' => true, 'kopplung' => $nr, 'adresse' => 'http://' . $_SERVER['HTTP_HOST'] . '/nextcloud-verbinden/' . $nr, 'gueltig_bis' => gmdate('Y-m-d\TH:i:s\Z', time() + 604800)]);
	}
	if ($weg === 'abholen') {
		$nr = (string)($in['kopplung'] ?? '');
		if (!isset($z['kopplungen'][$nr])) {
			fehler(404, 'kopplung_unbekannt');
		}
		$k = &$z['kopplungen'][$nr];
		if ($k['benutzt']) {
			fehler(409, 'code_benutzt');
		}
		if (!isset($k['code']) || !hash_equals($k['code'], (string)($in['code'] ?? ''))) {
			fehler(400, 'code_ungueltig');
		}
		if ($k['code_bis'] < time()) {
			unset($k['code']);
			fehler(410, 'code_abgelaufen');
		}
		$k['benutzt'] = true;
		if (!hash_equals($k['summe'], rtrim(strtr(base64_encode(hash('sha256', (string)($in['pruefwert'] ?? ''), true)), '+/', '-_'), '='))) {
			fehler(400, 'pruefwert_falsch');
		}
		$neu = $k['bereich'] === '';
		$bereich = $neu ? '10005-nextcloud-test-' . ++$z['nr'] : $k['bereich'];
		foreach ($z['verbindungen'] as &$alt) {
			if ($alt['bereich'] === $bereich && $alt['status'] === 'verbunden') {
				$alt['status'] = 'getrennt';
				$alt['grund'] = 'ersetzt';
			}
		}
		unset($alt);
		$token = geheim('nhs_' . zufall());
		$z['verbindungen'][$token] = ['bereich' => $bereich, 'status' => 'verbunden', 'grund' => null];
		$daten = ['ok' => true, 'token' => $token] + zugang($bereich) + ['neuer_bereich' => $neu, 'konto' => $z['konto'], 'speicher' => ['paket_bytes' => 1000000000000, 'belegt_bytes' => 0, 'papierkorb_bytes' => 0, 'frei_bytes' => 1000000000000]];
		if ($stoerung === 'verloren') {
			// Eingelöst, aber die Antwort reißt mittendrin ab
			sichern();
			header('Content-Type: application/json');
			header('Content-Length: 5000');
			exit(substr((string)json_encode($daten), 0, 60));
		}
		antwort(200, $daten);
	}
	$token = preg_match('/\ABearer (nhs_\S+)\z/', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $t) === 1 ? $t[1] : '';
	if (!isset($z['verbindungen'][$token])) {
		fehler(401, 'token_ungueltig');
	}
	$v = &$z['verbindungen'][$token];
	if ($weg === 'stand') {
		antwort(200, array_replace_recursive(['ok' => true,
			'verbindung' => ['status' => $v['status'], 'grund' => $v['grund'], 'bereich' => $v['bereich'], 'bereich_vorhanden' => true, 'schluessel_gueltig' => $v['status'] === 'verbunden', 'belegt_bytes' => 42000000000, 'konto' => $z['konto']],
			'speicher' => ['paket_bytes' => 1000000000000, 'belegt_bytes' => 61000000000, 'papierkorb_bytes' => 19000000000, 'frei_bytes' => 939000000000],
			'vertrag' => ['status' => 'aktiv', 'endet_am' => null, 'zahlung_offen_seit' => null],
			'adressen' => ['vergroessern' => 'http://' . $_SERVER['HTTP_HOST'] . '/account/product/7/rescale', 'verbindungen' => 'http://' . $_SERVER['HTTP_HOST'] . '/account/nextcloud-verbindungen', 'bezahlen' => null]], $z['stand']));
	}
	if ($weg === 'erneuern') {
		if ($v['status'] !== 'verbunden') {
			fehler(410, 'getrennt');
		}
		antwort(200, ['ok' => true] + zugang($v['bereich']));
	}
	if ($weg === 'trennen') {
		$v['status'] = 'getrennt';
		$v['grund'] = 'nextcloud';
		$z['schluessel'] = array_filter($z['schluessel'], static fn (string $b): bool => $b !== $v['bereich']);
		antwort(200, ['ok' => true, 'getrennt' => true]);
	}
	fehler(404, 'intern');
}

if (preg_match('~\A/s3/([^/]+)(?:/(.*))?\z~', $pfad, $t) === 1) {
	$z['s3'] = ($z['s3'] ?? 0) + 1;
	sichern();
	$s3 = static function (int $status, string $code): never {
		http_response_code($status);
		header('Content-Type: application/xml');
		exit('<?xml version="1.0"?><Error><Code>' . $code . '</Code><Message>' . $code . '</Message></Error>');
	};
	$id = preg_match('~Credential=([^/]+)/~', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $c) === 1 ? $c[1] : '';
	if (($z['stoerung']['s3'] ?? '') !== '') {
		$s3(503, 'ServiceUnavailable');
	}
	if (!isset($z['schluessel'][$id])) {
		$s3(403, 'InvalidAccessKeyId');
	}
	if ($z['schluessel'][$id] !== $t[1]) {
		$s3(403, 'AccessDenied');
	}
	$name = rawurldecode($t[2] ?? '');
	$ablage = $ordner . '/s3/' . $t[1];
	if (!is_dir($ablage)) {
		mkdir($ablage, 0700, true);
	}
	$ziel = $ablage . '/' . rawurlencode($name);
	if ($name === '') {
		header('Content-Type: application/xml');
		echo '<?xml version="1.0"?><ListBucketResult><EncodingType>url</EncodingType><IsTruncated>false</IsTruncated>';
		foreach (array_diff((array)scandir($ablage), ['.', '..']) as $d) {
			$n = rawurldecode((string)$d);
			if (str_starts_with($n, (string)($_GET['prefix'] ?? ''))) {
				echo '<Contents><Key>' . urlencode($n) . '</Key><Size>' . filesize($ablage . '/' . $d) . '</Size></Contents>';
			}
		}
		exit('</ListBucketResult>');
	}
	if ($methode === 'PUT') {
		file_put_contents($ziel, $koerper);
		exit;
	}
	if (!is_file($ziel)) {
		$s3(404, 'NoSuchKey');
	}
	if ($methode === 'DELETE') {
		unlink($ziel);
		http_response_code(204);
		exit;
	}
	$inhalt = (string)file_get_contents($ziel);
	if (preg_match('/\Abytes=(\d+)-(\d+)\z/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $r) === 1) {
		http_response_code(206);
		header("Content-Range: bytes $r[1]-$r[2]/" . strlen($inhalt));
		$inhalt = substr($inhalt, (int)$r[1], (int)$r[2] - (int)$r[1] + 1);
	}
	header('Content-Type: application/octet-stream');
	header('Content-Length: ' . strlen($inhalt));
	exit($methode === 'HEAD' ? '' : $inhalt);
}
$z['aufrufe'][] = 'sonst ' . $pfad;
fehler(404, 'intern');
