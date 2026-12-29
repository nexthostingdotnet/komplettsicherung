<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Ablauf für durchlauf.sh: spielt den Browser gegen eine echte Nextcloud und steuert die Attrappe.

[, $wurzel, $teil, $basis, $ordner, $attrappe] = $argv;
$gut = 0;
$schlecht = 0;

function pruefe(string $was, bool $ok, mixed $mehr = null): void {
	global $gut, $schlecht;
	$ok ? $gut++ : $schlecht++;
	echo ($ok ? '  ok     ' : '  FEHLER ') . $was . ($ok ? '' : ' -> ' . substr((string)json_encode($mehr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 900)) . "\n";
}
function gleich(string $was, mixed $soll, mixed $ist): void {
	pruefe($was, $soll === $ist, ['soll' => $soll, 'ist' => $ist]);
}
function occ(string ...$teile): string {
	global $basis;
	return (string)shell_exec('cd ' . escapeshellarg($basis . '/web') . ' && sudo -u nc php occ ' . implode(' ', array_map('escapeshellarg', $teile)) . ' 2>&1');
}
/** @param array<string, mixed> $setzen */
function steuern(array $setzen = []): array {
	global $attrappe;
	$c = curl_init($attrappe . '/_steuern');
	curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => (string)json_encode((object)$setzen)]);
	return (array)json_decode((string)curl_exec($c), true);
}
/** Aufrufe der App an die Attrappe seit dem letzten Mal */
function aufrufe(): array {
	static $gesehen = 0;
	$alle = steuern()['aufrufe'] ?? [];
	$neu = array_slice($alle, $gesehen);
	$gesehen = count($alle);
	return $neu;
}
/** Bis zu dieser Uhrzeit warten, mit Luft: Die Wanduhr in WSL springt immer wieder um Sekunden zurück */
function warteBis(int $zeit): void {
	while (time() <= $zeit + 3) {
		sleep(1);
	}
}
function stoerung(string $weg, string $art): void {
	steuern(['stoerung' => [$weg => $art]]);
}

/** Browser mit eigenem Cookie-Speicher, der SameSite beachtet. */
final class Browser {
	/** @var array<string, array{wert: string, strikt: bool, dauer: bool}> */
	public array $kekse = [];
	public int $status = 0;
	public string $text = '';
	public string $weiter = '';
	public array $kopf = [];
	private string $marke = '';
	/** „Name:Passwort“: Wichtige Endpunkte verlangen das Passwort bei jedem Aufruf */
	private string $zugang = '';

	public function __construct(
		private string $wurzel,
	) {
	}

	/** @param bool $fremd Aufruf kommt von einer anderen Seite: strikte Cookies bleiben weg */
	public function hole(string $adresse, bool $fremd = false, string $art = 'text/html', string $methode = 'GET', ?string $koerper = null, array $mehr = []): self {
		$c = $this->bereit($adresse, $fremd, $art, $methode, $koerper, $mehr);
		$this->fertig((string)curl_exec($c), $c);
		return $this;
	}

	public function bereit(string $adresse, bool $fremd, string $art, string $methode = 'GET', ?string $koerper = null, array $mehr = []): CurlHandle {
		$kekse = [];
		foreach ($this->kekse as $name => $k) {
			if (!$fremd || !$k['strikt']) {
				$kekse[] = $name . '=' . $k['wert'];
			}
		}
		$c = curl_init(str_starts_with($adresse, 'http') ? $adresse : $this->wurzel . $adresse);
		curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_TIMEOUT => 120,
			CURLOPT_HTTPHEADER => ['Accept: ' . $art, 'Cookie: ' . implode('; ', $kekse), ...$mehr]]);
		if ($koerper !== null) {
			curl_setopt($c, CURLOPT_POSTFIELDS, $koerper);
		}
		return $c;
	}

	public function fertig(string $roh, CurlHandle $c): void {
		$laenge = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
		$this->status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
		$this->text = substr($roh, $laenge);
		$this->weiter = '';
		$this->kopf = explode("\r\n", substr($roh, 0, $laenge));
		foreach ($this->kopf as $zeile) {
			if (preg_match('/\ASet-Cookie: ([^=]+)=([^;]*)(.*)\z/i', $zeile, $t) === 1) {
				if ($t[2] === 'deleted' || str_contains($t[3], 'Max-Age=0')) {
					unset($this->kekse[$t[1]]);
				} else {
					$this->kekse[$t[1]] = ['wert' => $t[2], 'strikt' => stripos($t[3], 'samesite=strict') !== false, 'dauer' => stripos($t[3], 'expires=') !== false];
				}
			} elseif (preg_match('/\ALocation: (.*)\z/i', $zeile, $t) === 1) {
				$this->weiter = $t[1];
			}
		}
		if (preg_match('/data-requesttoken="([^"]+)"/', $this->text, $t) === 1) {
			$this->marke = html_entity_decode($t[1]);
		}
	}

	public function anmelden(string $nutzer): self {
		global $basis, $ordner;
		[, $passwort] = explode(' ', trim((string)file_get_contents($nutzer === 'admin' ? $basis . '/zugang.txt' : "$ordner/$nutzer.txt")));
		$this->zugang = $nutzer . ':' . $passwort;
		$this->hole('/index.php/login');
		$this->hole('/index.php/login', false, 'text/html', 'POST', http_build_query(['user' => $nutzer, 'password' => $passwort, 'requesttoken' => $this->marke]), ['Origin: ' . preg_replace('~(https?://[^/]+).*~', '$1', $this->wurzel)]);
		if (!str_contains($this->weiter, '/apps/') && !str_contains($this->weiter, '/settings')) {
			throw new RuntimeException("Anmeldung $nutzer: $this->status $this->weiter");
		}
		return $this->hole('/index.php/settings/user');
	}

	/** Browser zu und wieder auf: Sitzungscookies weg, dauerhafte bleiben (außer denen der Anmeldung) */
	public function neueSitzung(): self {
		$this->kekse = array_filter($this->kekse, static fn (array $k, string $n): bool => $k['dauer'] && !in_array($n, ['nc_username', 'nc_token', 'nc_session_id'], true), ARRAY_FILTER_USE_BOTH);
		return $this;
	}

	/** Endpunkt der App, wie ihn die Oberfläche ruft */
	public function app(string $weg, ?array $daten = [], string $methode = 'POST'): array {
		$this->hole('/index.php/apps/komplettsicherung/nexthosting/' . $weg, false, 'application/json', $methode, $methode === 'GET' ? null : (string)json_encode((object)$daten),
			['Content-Type: application/json', 'requesttoken: ' . $this->marke, ...($methode === 'GET' ? [] : ['Authorization: Basic ' . base64_encode($this->zugang)])]);
		return (array)json_decode($this->text, true);
	}

	public function stand(): array {
		return $this->app('stand', null, 'GET')['stand'] ?? [];
	}

	/** Zustimmen bei der Attrappe, wo jemand angemeldet ist → Rücksprungadresse */
	public function zustimmen(string $adresse, string $bereich = ''): string {
		$b = new self('');
		$b->hole($adresse . '/ja' . ($bereich === '' ? '' : '?bereich=' . $bereich));
		return $b->weiter;
	}

	/** „Ja, das ist mein Konto“: ein Klick, ohne Passwort */
	public function ja(): array {
		return $this->app('bestaetigen', ['id' => $this->stand()['wartet']['id'] ?? '']);
	}

	public function uebernehmen(array $mehr = []): array {
		return $this->app('uebernehmen', ['id' => $this->stand()['wartet']['id'] ?? ''] + $mehr);
	}

	/** Ganzer Weg samt Klick, wenn der reicht; ohne Störung */
	public function verbinden(string $bereich = ''): array {
		$a = $this->app('starten');
		$this->hole($this->zustimmen($a['adresse'], $bereich), true);
		if (($this->stand()['wartet']['passwort'] ?? true) === false) {
			$this->ja();
		}
		return $this->stand();
	}

	public function meldungenWeg(): void {
		$this->hole('/ocs/v2.php/apps/notifications/api/v2/notifications', false, 'application/json', 'DELETE', null, ['OCS-APIRequest: true', 'requesttoken: ' . $this->marke]);
	}

	/** @return list<string> Arten der offenen Benachrichtigungen */
	public function meldungen(): array {
		$this->hole('/ocs/v2.php/apps/notifications/api/v2/notifications?format=json', false, 'application/json', 'GET', null, ['OCS-APIRequest: true', 'requesttoken: ' . $this->marke]);
		$aus = [];
		foreach (json_decode($this->text, true)['ocs']['data'] ?? [] as $n) {
			if ($n['app'] === 'komplettsicherung') {
				$aus[] = $n['object_id'];
				$GLOBALS['meldungstexte'][$n['object_id']] = $n['subject'] . ' | ' . $n['message'];
			}
		}
		sort($aus);
		return $aus;
	}
}

/** Täglichen Job laufen lassen, als wäre ein Tag um */
function tag(): void {
	static $id = null;
	if ($id === null) {
		$liste = json_decode(occ('background-job:list', '--class=OCA\\Komplettsicherung\\Nexthosting\\StandJob', '--output=json'), true);
		$id = (string)($liste[0]['id'] ?? '');
	}
	$roh = json_decode(occ('config:app:get', 'komplettsicherung', 'nexthosting_stand'), true);
	if (is_array($roh)) {
		occ('config:app:set', 'komplettsicherung', 'nexthosting_stand', '--lazy', '--sensitive', '--value=' . json_encode(['naechster' => 0] + $roh));
	}
	occ('background-job:execute', $id, '--force-execute');
	// Webprozesse halten App-Einstellungen 3 Sekunden im APCu und sehen Änderungen von occ und cron erst danach
	warteBis(time() + 3);
}
function leeren(): void {
	foreach (['kopplungen', 'verbraucht', 'verbindung', 'wartend', 'stand', 'ergebnis', 'gemeldet'] as $f) {
		occ('config:app:delete', 'komplettsicherung', 'nexthosting_' . $f);
	}
	occ('config:app:delete', 'komplettsicherung', 'speicherziel');
	aufrufe();
}
function ziel(): ?array {
	return json_decode(occ('config:app:get', 'komplettsicherung', 'speicherziel'), true);
}

for ($i = 0; $i < 50 && @file_get_contents($wurzel . '/status.php') === false; $i++) {
	usleep(200000);
}
leeren();
$rueckpfad = '/apps/komplettsicherung/nexthosting/zurueck';
$admin = (new Browser($wurzel))->anmelden('admin');

if ($teil === 'unterordner') {
	echo "\nNextcloud im Unterordner\n";
	$a = $admin->app('starten');
	$k = array_values(steuern()['kopplungen']);
	$rueck = end($k)['rueck'] ?? '';
	pruefe('Rückadresse enthält den Unterordner', str_starts_with($rueck, $wurzel . '/') && str_ends_with($rueck, $rueckpfad), $rueck);
	$admin->hole($admin->zustimmen($a['adresse']), true);
	pruefe('Weiterleitung in den Unterordner, ohne code', str_starts_with($admin->weiter, $wurzel . '/') && !str_contains($admin->weiter, 'code='), $admin->weiter);
	$admin->ja();
	gleich('Verbunden', 'verbunden', $admin->stand()['zustand'] ?? null);
	$admin->app('starten');
	pruefe('Cookie gilt nur für den Unterordner', (bool)preg_grep('~komplettsicherung_nexthosting=.*path=/cloud;.*HttpOnly; SameSite=Lax~i', $admin->kopf), $admin->kopf);
	$admin->app('trennen');
	leeren();
	echo "ERGEBNIS Unterordner: $gut gut, $schlecht Fehler\n";
	exit($schlecht === 0 ? 0 : 1);
}

echo "\n1. Ohne Klick geht nichts hinaus\n";
tag();
$admin->stand();
gleich('Kein Aufruf nach Einrichten, Job und Seitenaufruf', [], aufrufe());
gleich('Zustand aus', 'aus', $admin->stand()['zustand'] ?? null);

echo "\n2. Guter Weg\n";
$a = $admin->app('starten', ['groesse_bytes' => 182000000000]);
pruefe('Starten liefert die Adresse', $admin->status === 200 && str_starts_with($a['adresse'] ?? '', $attrappe . '/nextcloud-verbinden/'), $a);
$k = array_values(steuern()['kopplungen']);
gleich('Geschätzte Größe kam an', 182000000000, end($k)['groesse'] ?? null);
gleich('Zustand unterwegs', 'unterwegs', $a['stand']['zustand'] ?? null);
$rueck = $admin->zustimmen($a['adresse']);
$admin->hole($rueck, true);
pruefe('Rücksprung leitet weiter, ohne code und state', $admin->status === 303 && !preg_match('/code=|state=/', $admin->weiter) && str_contains($admin->weiter, 'nexthosting=zurueck'), [$admin->status, $admin->weiter]);
pruefe('Kein Referrer, kein Zwischenspeicher', (bool)preg_grep('/^Referrer-Policy: no-referrer/i', $admin->kopf) && (bool)preg_grep('/^Cache-Control: .*no-store/i', $admin->kopf), $admin->kopf);
$s = $admin->stand();
pruefe('Wartet auf das Ja zum Konto, noch kein Ziel', $s['zustand'] === 'wartet' && $s['wartet']['konto'] === 'er…@beispiel.de' && $s['wartet']['passwort'] === false
	&& array_column($s['wartet']['gruende'], 'code') === ['konto'] && str_contains($s['wartet']['gruende'][0]['text'], 'er…@beispiel.de') && ziel() === null, $s);
$e = $admin->app('bestaetigen', ['id' => 'falsch']);
pruefe('Ja zu etwas anderem: abgelehnt', $admin->status === 409 && $e['fehler'] === 'geaendert' && ziel() === null, $e);
$admin->ja();
$s = $admin->stand();
gleich('Konto steht an der Verbindung', 'er…@beispiel.de', $s['verbindung']['konto'] ?? null);
pruefe('Nachricht an alle Admins nennt das Konto', $admin->meldungen() === ['verbunden'] && str_contains($GLOBALS['meldungstexte']['verbunden'], 'er…@beispiel.de'), $GLOBALS['meldungstexte'] ?? null);
pruefe('Verbunden, Ziel aktiv, neuer Bereich', $s['zustand'] === 'verbunden' && $s['verbindung']['ziel_aktiv'] && $s['verbindung']['neuer_bereich'] === true, $s);
gleich('Alle Schritte der Probe gut', ['gut'], array_values(array_unique(array_column($s['ergebnis']['schritte'] ?? [], 'ergebnis'))));
gleich('Genau zwei Aufrufe', ['POST anfrage', 'POST abholen'], aufrufe());
$z = ziel();
pruefe('Als S3-Ziel eingetragen, Geheimnis verschlüsselt', $z['art'] === 's3' && $z['werte']['bucket'] === $s['verbindung']['bereich'] && strlen($z['geheim']) > 100, $z);
$admin->app('stand');
pruefe('Stand von Hand', $admin->status === 200 && ($admin->stand()['stand']['speicher']['belegt'] ?? 0) === 61000000000, $admin->text);
$bereich = $s['verbindung']['bereich'];

echo "\n3. Falscher, doppelter und gleichzeitiger state\n";
aufrufe();
$admin->hole($rueck, true);
pruefe('Doppelter state: kein zweiter Aufruf, Ergebnis bleibt', aufrufe() === [] && str_contains($admin->weiter, 'nexthosting=zurueck') && $admin->stand()['zustand'] === 'verbunden', $admin->weiter);
$admin->hole('/index.php' . $rueckpfad . '?code=' . str_repeat('A', 43) . '&state=' . str_repeat('B', 43), true);
pruefe('Fremder state: kein Aufruf', aufrufe() === [] && str_contains($admin->weiter, 'nexthosting=unbekannt'), $admin->weiter);
foreach (['', '?code[]=1&state[]=2', '?state=' . str_repeat('B', 43), '?code=%00&state=%00'] as $kaputt) {
	$admin->hole('/index.php' . $rueckpfad . $kaputt, true);
	pruefe('Kaputter Rücksprung „' . $kaputt . '“', $admin->status === 303 && aufrufe() === [], $admin->status);
}
leeren();
$rueck = $admin->zustimmen($admin->app('starten')['adresse']);
$m = curl_multi_init();
$c = [];
for ($i = 0; $i < 3; $i++) {
	curl_multi_add_handle($m, $c[$i] = $admin->bereit($rueck, true, 'text/html'));
}
do {
	curl_multi_exec($m, $laufend);
	curl_multi_select($m, 0.2);
} while ($laufend > 0);
gleich('Drei gleichzeitige Rücksprünge: einmal eingelöst', 1, count(array_keys(aufrufe(), 'POST abholen', true)));
$admin->ja();
gleich('… und nach dem Ja verbunden', 'verbunden', $admin->stand()['zustand']);

echo "\n4. Wer darf\n";
leeren();
$a = $admin->app('starten');
$rueck = $admin->zustimmen($a['adresse']);
aufrufe();
$gast = new Browser($wurzel);
$gast->hole($rueck, true);
pruefe('Nicht angemeldet: Anmeldeseite, nichts eingelöst', str_contains($gast->weiter, '/login') && aufrufe() === [], [$gast->status, $gast->weiter]);
$nutzer = (new Browser($wurzel))->anmelden('nutzer');
$nutzer->hole($rueck, true);
pruefe('Kein Admin: 403, nichts eingelöst', $nutzer->status === 403 && aufrufe() === [], $nutzer->status);
foreach (['starten', 'nochmal', 'uebernehmen', 'verwerfen', 'abbrechen', 'erneuern', 'trennen', 'stand'] as $weg) {
	$nutzer->app($weg);
	$nutzerStatus[] = $nutzer->status;
}
$nutzer->app('stand', null, 'GET');
gleich('Kein Admin: alle Endpunkte 403', [403], array_values(array_unique([...$nutzerStatus, $nutzer->status])));
$admin->hole('/index.php/apps/komplettsicherung/nexthosting/starten', false, 'application/json', 'POST', '{}', ['Content-Type: application/json']);
pruefe('Ohne CSRF-Token: 412', $admin->status === 412 && aufrufe() === [], $admin->status);
$admin->hole('/index.php/apps/komplettsicherung/nexthosting/trennen', true, 'text/html', 'POST', '{}', ['Content-Type: text/plain']);
pruefe('Formular auf fremder Seite: abgewiesen', $admin->status === 303 && $admin->weiter === '/' && aufrufe() === [], [$admin->status, $admin->weiter]);

echo "\n5. Neue Anmeldung, anderer Browser, anderer Admin\n";
$admin->neueSitzung();
$admin->hole($rueck, true);
pruefe('Selber Browser, Sitzung abgelaufen: erst Anmeldeseite', str_contains($admin->weiter, '/login'), $admin->weiter);
$admin->anmelden('admin')->hole($rueck, true);
gleich('… nach neuer Anmeldung reicht der Klick', false, $admin->stand()['wartet']['passwort'] ?? null);
$admin->ja();
gleich('… dann verbunden', 'verbunden', $admin->stand()['zustand']);
leeren();
$rueck = $admin->zustimmen($admin->app('starten')['adresse']);
$anderer = (new Browser($wurzel))->anmelden('admin');
$anderer->hole($rueck, true);
$s = $anderer->stand();
pruefe('Anderer Browser: wartet auf ein Ja, kein Ziel', $s['zustand'] === 'wartet' && array_column($s['wartet']['gruende'], 'code') === ['anderer_browser', 'konto'] && $s['wartet']['passwort'] === true && ziel() === null, $s);
$e = $anderer->ja();
pruefe('… der Klick allein reicht nicht', $anderer->status === 409 && $e['fehler'] === 'passwort' && ziel() === null, $e);
$anderer->uebernehmen();
pruefe('… mit Passwort verbunden', $anderer->status === 200 && $anderer->stand()['zustand'] === 'verbunden', $anderer->text);
leeren();
$rueck = $admin->zustimmen($admin->app('starten')['adresse']);
$chefin = (new Browser($wurzel))->anmelden('admin2');
$chefin->hole($rueck, true);
gleich('Anderer Admin: alle Gründe', ['anderer_browser', 'anderer_nutzer', 'konto'], array_column($chefin->stand()['wartet']['gruende'] ?? [], 'code'));
aufrufe();
$chefin->app('verwerfen');
pruefe('Ablehnen: abgemeldet, nichts bleibt', aufrufe() === ['POST trennen'] && $chefin->stand()['zustand'] === 'aus' && ziel() === null, $chefin->text);

echo "\n6. Anderes Ziel und vorhandene Sicherung\n";
leeren();
$fremdesZiel = ['art' => 'webdav', 'werte' => ['adresse' => 'https://dav.example.com', 'nutzer' => 'x', 'ordner' => 'y'], 'geheim' => 'x'];
occ('config:app:set', 'komplettsicherung', 'speicherziel', '--lazy', '--sensitive', '--value=' . json_encode($fremdesZiel));
$s = $admin->verbinden($bereich);
pruefe('Vorhandenes Ziel bleibt, Rückfrage', $s['zustand'] === 'wartet' && $s['wartet']['ersetzt_ziel'] === true && ziel()['art'] === 'webdav', $s);
gleich('Vorhandene Sicherung gemeldet', false, $s['wartet']['neuer_bereich']);
$e = $admin->uebernehmen();
pruefe('Ohne Zusage zum Ersetzen: 409', $admin->status === 409 && $e['fehler'] === 'anderes_ziel' && ziel()['art'] === 'webdav', $e);
$admin->uebernehmen(['ziel_ersetzen' => true]);
$s = $admin->stand();
pruefe('Mit Zusage ersetzt, derselbe Bereich', $s['zustand'] === 'verbunden' && $s['verbindung']['bereich'] === $bereich && $s['verbindung']['neuer_bereich'] === false && ziel()['art'] === 's3', $s);
$alt = ziel()['werte']['schluessel_id'];
$s = $admin->verbinden($bereich);
pruefe('Neu verbinden mit demselben Bereich: nur der Schlüssel wechselt, ohne Rückfrage', $s['zustand'] === 'verbunden' && ziel()['werte']['schluessel_id'] !== $alt, $s);

steuern(['konto' => 'fr…@example.com']);
$alt = ziel()['werte']['schluessel_id'];
$admin->hole($admin->zustimmen($admin->app('starten')['adresse'], $bereich), true);
$s = $admin->stand();
pruefe('Derselbe Bereich, anderes Konto: fragt wieder', $s['zustand'] === 'wartet' && $s['wartet']['konto'] === 'fr…@example.com' && ziel()['werte']['schluessel_id'] === $alt, $s);
leeren();
steuern(['konto' => null]);
$admin->hole($admin->zustimmen($admin->app('starten')['adresse']), true);
$s = $admin->stand();
pruefe('Ohne Konto: wartet und sagt es', $s['zustand'] === 'wartet' && $s['wartet']['konto'] === null && array_column($s['wartet']['gruende'], 'code') === ['konto_fehlt'] && ziel() === null, $s);
$admin->ja();
gleich('… nach dem Ja verbunden', 'verbunden', $admin->stand()['zustand']);
steuern(['konto' => 'er…@beispiel.de']);

echo "\n7. Codes und Ausfälle beim Abholen\n";
leeren();
$a = $admin->app('starten');
$nr = basename($a['adresse']);
$rueck = $admin->zustimmen($a['adresse']);
steuern(['kopplungen' => [$nr => ['code_bis' => 1]]]);
$admin->hole($rueck, true);
$s = $admin->stand();
pruefe('Abgelaufener Code: Adresse bleibt zum Fortsetzen', $s['ergebnis']['code'] === 'code_abgelaufen' && $s['unterwegs']['adresse'] === $a['adresse'], $s);
$admin->hole($admin->zustimmen($a['adresse']), true);
$admin->ja();
gleich('… erneut zugestimmt: verbunden', 'verbunden', $admin->stand()['zustand']);
leeren();
$a = $admin->app('starten');
$rueck = $admin->zustimmen($a['adresse']);
steuern(['kopplungen' => [basename($a['adresse']) => ['benutzt' => true]]]);
$admin->hole($rueck, true);
$s = $admin->stand();
pruefe('Benutzter Code: neu starten', $s['ergebnis']['code'] === 'code_benutzt' && $s['zustand'] === 'aus', $s);

$mitStoerung = static function (string $art) use ($admin): array {
	leeren();
	$rueck = $admin->zustimmen($admin->app('starten')['adresse']);
	stoerung('abholen', $art);
	$start = microtime(true);
	$admin->hole($rueck, true);
	$dauer = microtime(true) - $start;
	stoerung('abholen', '');
	return [$admin->stand(), $dauer];
};
[$s] = $mitStoerung('503');
pruefe('503: derselbe Code bleibt', $s['ergebnis']['code'] === 'speicher_nicht_erreichbar' && is_int($s['unterwegs']['nochmal_ab']), $s);
warteBis($s['ergebnis']['nochmal_ab']);
$admin->app('nochmal');
$status = $admin->status;
$admin->ja();
pruefe('… noch einmal: verbunden', $status === 200 && $admin->stand()['zustand'] === 'verbunden', $admin->text);
[$s] = $mitStoerung('429');
pruefe('429: Retry-After übernommen', $s['ergebnis']['code'] === 'zu_oft' && $s['ergebnis']['nochmal_ab'] - $s['ergebnis']['zeit'] === 77, $s['ergebnis']);
$e = $admin->app('nochmal');
pruefe('… zu früh noch einmal: warten', $admin->status === 409 && $e['fehler'] === 'warten' && $e['warten'] > 60, $e);
[$s] = $mitStoerung('429html');
pruefe('429 ohne unser JSON', $s['ergebnis']['code'] === 'zu_oft' && $s['ergebnis']['nochmal_ab'] - $s['ergebnis']['zeit'] === 5, $s['ergebnis']);
[$s] = $mitStoerung('kaputt');
gleich('Kaputtes JSON: intern', 'intern', $s['ergebnis']['code']);
[$s] = $mitStoerung('umleitung');
pruefe('Umleitung nicht verfolgt', $s['ergebnis']['code'] === 'intern' && !in_array('sonst /_umgeleitet', aufrufe(), true), $s['ergebnis']);
[$s, $dauer] = $mitStoerung('riesig');
pruefe('Riesige Antwort (125 MB ohne Längenangabe) früh abgebrochen', $s['ergebnis']['technik'] === 'antwort_zu_gross' && $dauer < 5, [$s['ergebnis'], $dauer]);
[$s] = $mitStoerung('verloren');
gleich('Verlorene Antwort: nicht erreichbar', 'nicht_erreichbar', $s['ergebnis']['code']);
gleich('… Wartezeit eine Minute', 60, $s['ergebnis']['nochmal_ab'] - $s['ergebnis']['zeit']);
warteBis($s['ergebnis']['nochmal_ab']);
$e = $admin->app('nochmal');
pruefe('… danach code_benutzt: neu verbinden', $admin->status === 409 && $e['fehler'] === 'code_benutzt' && $e['stand']['zustand'] === 'aus', $e);

echo "\n8. Probe des Speichers scheitert\n";
leeren();
$rueck = $admin->zustimmen($admin->app('starten')['adresse']);
stoerung('s3', '503');
$admin->hole($rueck, true);
$admin->ja();
$s = $admin->stand();
pruefe('Zugangsdaten behalten, nicht eingetragen', $s['zustand'] === 'wartet' && $s['ergebnis']['code'] === 'pruefung' && ziel() === null, $s);
stoerung('s3', '');
$admin->uebernehmen();
gleich('Später übernommen, ohne neu zu verbinden', 'verbunden', $admin->stand()['zustand']);

echo "\n9. Erneuern\n";
$alt = ziel()['werte']['schluessel_id'];
$e = $admin->app('erneuern');
pruefe('Neuer Schlüssel eingetragen und geprüft', $admin->status === 200 && ziel()['werte']['schluessel_id'] !== $alt && $e['stand']['ergebnis']['code'] === 'erneuert' && end($e['stand']['ergebnis']['schritte'])['ergebnis'] === 'gut', $e);
stoerung('erneuern', '503');
$alt = ziel()['werte']['schluessel_id'];
$e = $admin->app('erneuern');
pruefe('Ausfall: alter Schlüssel bleibt', $admin->status === 409 && $e['fehler'] === 'speicher_nicht_erreichbar' && ziel()['werte']['schluessel_id'] === $alt, $e);
stoerung('erneuern', '');

echo "\n10. Täglicher Stand und Benachrichtigungen\n";
foreach ([$admin, $chefin] as $wer) {
	$wer->meldungenWeg();
}
tag();
gleich('Normal: keine Nachricht', [], $admin->meldungen());
steuern(['stand' => ['vertrag' => ['status' => 'gesperrt', 'zahlung_offen_seit' => '2026-12-01'], 'verbindung' => ['schluessel_gueltig' => false], 'adressen' => ['bezahlen' => $attrappe . '/account/rechnung/1']]]);
tag();
tag();
gleich('Gesperrt: eine Nachricht, auch nach zwei Tagen', ['vertrag'], $admin->meldungen());
gleich('Andere Admins bekommen sie auch, Nutzer nicht', [['vertrag'], []], [$chefin->meldungen(), $nutzer->meldungen()]);
gleich('Hinweise mit Adresse zum Bezahlen', [['gesperrt', $attrappe . '/account/rechnung/1'], ['zahlung_offen', $attrappe . '/account/rechnung/1']], array_map(static fn (array $h): array => [$h['code'], $h['adresse']], $admin->stand()['hinweise']));
steuern(['stand' => ['vertrag' => ['status' => 'aktiv', 'zahlung_offen_seit' => null, 'endet_am' => '2027-02-01T00:00:00Z'], 'verbindung' => ['schluessel_gueltig' => true], 'speicher' => ['belegt_bytes' => 850000000000], 'adressen' => ['bezahlen' => null]]]);
tag();
gleich('Entsperrt, Enddatum, Platz knapp', ['ende', 'platz'], $admin->meldungen());
pruefe('Nachricht nennt das Datum', str_contains($GLOBALS['meldungstexte']['ende'], '2027'), $GLOBALS['meldungstexte']);
foreach (['500', '429html', 'kaputt', 'ausgeschaltet', 'riesig'] as $art) {
	stoerung('stand', $art);
	tag();
	$s = $admin->stand();
	pruefe("Störung „{$art}“: nicht getrennt, alter Stand bleibt", $s['zustand'] === 'verbunden' && $s['stand']['speicher']['belegt'] === 850000000000 && $admin->meldungen() === ['ende', 'platz'], $s);
}
stoerung('stand', '');
steuern(['stand' => ['vertrag' => ['endet_am' => null], 'verbindung' => ['schluessel_gueltig' => false], 'speicher' => ['belegt_bytes' => 100]]]);
tag();
gleich('Schlüssel ungültig, Rest erledigt', ['schluessel'], $admin->meldungen());
$weiter = $attrappe . '/account/nextcloud-verbindungen/fortsetzen';
$bis = gmdate('Y-m-d\TH:i:s\Z', time() + 90 * 86400);
steuern(['stand' => ['vertrag' => ['status' => 'beendet', 'aufbewahrt_bis' => $bis], 'adressen' => ['fortsetzen' => $weiter]]]);
tag();
$s = $admin->stand();
pruefe('Vertrag beendet: eine Nachricht mit Datum, Weg zum Fortsetzen', $admin->meldungen() === ['vertrag'] && str_contains($GLOBALS['meldungstexte']['vertrag'], 'kept until') && [$s['hinweise'][0]['code'], $s['hinweise'][0]['adresse']] === ['beendet', $weiter] && $s['stand']['aufbewahrt_bis'] === strtotime($bis), $s);
steuern(['stand' => ['vertrag' => ['status' => 'aktiv', 'aufbewahrt_bis' => null], 'verbindung' => ['schluessel_gueltig' => true], 'adressen' => ['fortsetzen' => null]]]);
tag();
pruefe('Fortgesetzt: Nachricht weg, ohne neu zu verbinden', $admin->meldungen() === [] && $admin->stand()['hinweise'] === [] && ziel() !== null, $admin->stand());
steuern(['stand' => ['verbindung' => ['status' => 'getrennt', 'grund' => 'kunde']]]);
tag();
$s = $admin->stand();
pruefe('Im Kundenbereich getrennt', $admin->meldungen() === ['getrennt'] && $s['zustand'] === 'getrennt' && $s['stand']['grund'] === 'kunde', $s);

echo "\n11. Trennen\n";
aufrufe();
$e = $admin->app('trennen');
pruefe('Getrennt, Ziel entfernt, Nachricht zurückgenommen', $e['getrennt']['abgemeldet'] === true && $e['getrennt']['ziel_entfernt'] === true && ziel() === null && $admin->meldungen() === [] && aufrufe() === ['POST trennen'], $e);
pruefe('Sagt, dass Sicherungen und Vertrag bleiben', str_contains($e['stand']['ergebnis']['text'], 'are kept'), $e['stand']['ergebnis']);
steuern(['stand' => ['verbindung' => ['status' => 'verbunden', 'grund' => null, 'schluessel_gueltig' => true]]]);
$admin->verbinden();
occ('config:system:set', 'komplettsicherung_nexthosting_url', '--value=http://127.0.0.1:8196');
$start = microtime(true);
$e = $admin->app('trennen');
pruefe('Server aus: trotzdem getrennt', $admin->status === 200 && $e['getrennt']['abgemeldet'] === false && $e['stand']['zustand'] === 'aus' && ziel() === null && microtime(true) - $start < 12, $e);
pruefe('… mit Hinweis auf den Kundenbereich', str_contains($e['stand']['ergebnis']['text'], 'customer area') && str_contains($e['stand']['ergebnis']['text'], 'are kept'), $e['stand']['ergebnis']);
$e = $admin->app('starten');
pruefe('Server aus: Starten sagt nicht erreichbar', $admin->status === 409 && $e['fehler'] === 'nicht_erreichbar', $e);
occ('config:system:set', 'komplettsicherung_nexthosting_url', '--value=' . $attrappe);

echo "\n12. occ komplettsicherung:verbinden\n";
$aus = occ('komplettsicherung:verbinden');
preg_match('~' . preg_quote($attrappe, '~') . '/nextcloud-verbinden/[0-9a-f]{32}~', $aus, $t);
pruefe('Zeigt Adresse und Rücksprung', isset($t[0]) && str_contains($aus, $rueckpfad), $aus);
$admin->hole($admin->zustimmen($t[0] ?? ''), true);
gleich('Braucht danach ein Ja mit Passwort', ['anderer_browser', 'konto'], array_column($admin->stand()['wartet']['gruende'] ?? [], 'code'));
$admin->uebernehmen();
gleich('… dann verbunden', 'verbunden', $admin->stand()['zustand']);

echo "\n13. Geheimnisse\n";
$geheim = array_values(array_unique(steuern()['geheim']));
$orte = ['Nextcloud-Protokoll' => (string)@file_get_contents($basis . '/daten/nextcloud.log'), 'Datenbank' => (string)file_get_contents($basis . '/daten/owncloud.db') . (string)@file_get_contents($basis . '/daten/owncloud.db-wal'),
	'Antworten an den Browser' => (string)json_encode($admin->stand())];
foreach ($orte as $ort => $inhalt) {
	$funde = array_filter($geheim, static fn (string $g): bool => str_contains($inhalt, $g));
	gleich("$ort: keines von " . count($geheim) . ' Geheimnissen', 0, count($funde));
}
$eigene = array_filter(explode("\n", $orte['Nextcloud-Protokoll']), static fn (string $z): bool => str_contains($z, '"app":"komplettsicherung"') || str_contains($z, 'Komplettsicherung'));
$schwer = array_filter($eigene, static fn (string $z): bool => (int)(json_decode($z, true)['level'] ?? 0) >= 3);
gleich('Keine Fehler der App im Protokoll', [], array_map(static fn (string $z): string => substr((string)(json_decode($z, true)['message'] ?? ''), 0, 200), array_values($schwer)));
leeren();
echo "ERGEBNIS: $gut gut, $schlecht Fehler\n";
exit($schlecht === 0 ? 0 : 1);
