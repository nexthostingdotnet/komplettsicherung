<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;

class VerbindenTest extends NexthostingTestfall {
	public function testStartSchicktWasDieSchnittstelleVerlangt(): void {
		$this->antworten[] = self::anfrageGut();
		self::assertSame('https://nexthosting.net/nextcloud-verbinden/' . self::KOPPLUNG, $this->verbinden->starten('admin', self::BROWSER, 182000000000));
		$a = $this->gesendet();
		self::assertSame('https://nexthosting.net/nextcloud-sicherung/anfrage', $this->anfragen[0]['url']);
		self::assertSame($this->rueckadresse, $a['rueckadresse']);
		self::assertSame('S256', $a['methode']);
		self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $a['pruefsumme']);
		self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $a['state']);
		self::assertSame(['Cloud der Praxis', '1.0.0', 'de', 182000000000], [$a['name'], $a['version'], $a['sprache'], $a['groesse_bytes']]);
		$o = $this->anfragen[0]['optionen'];
		self::assertFalse($o['allow_redirects']);
		self::assertLessThanOrEqual(15, $o['timeout']);
		self::assertArrayNotHasKey('nextcloud', $o);
	}

	public function testGroesseIstFreiwillig(): void {
		$this->starten();
		self::assertArrayNotHasKey('groesse_bytes', $this->gesendet());
	}

	public function testStateUndPruefwertStehenNichtLesbarInDenEinstellungen(): void {
		$state = $this->starten();
		$k = $this->kopplungen->alle()[0];
		self::assertNotSame($state, $k['state']);
		self::assertNotSame(self::BROWSER, $k['browser']);
		$alles = implode(' ', $this->einstellungen);
		foreach ([$state, $k['pruefwert'], self::BROWSER] as $geheim) {
			self::assertStringNotContainsString($geheim, $alles);
		}
	}

	public function testPruefwertPasstZurPruefsumme(): void {
		$state = $this->starten();
		$summe = $this->gesendet()['pruefsumme'];
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$a = $this->gesendet();
		self::assertSame([self::KOPPLUNG, self::CODE], [$a['kopplung'], $a['code']]);
		self::assertSame($summe, rtrim(strtr(base64_encode(hash('sha256', $a['pruefwert'], true)), '+/', '-_'), '='));
	}

	public function testFremdeWeiterleitungsadresseWirdAbgelehnt(): void {
		foreach (['https://nexthosting.net.evil.example/x', 'http://nexthosting.net/x', 'https://nexthosting.net@evil.example/', 'https://evil.example/', '//nexthosting.net/x', "https://nexthosting.net/x\nLocation: y", 'https://nexthosting.net'] as $adresse) {
			$this->antworten[] = [201, self::json(['ok' => true, 'kopplung' => self::KOPPLUNG, 'adresse' => $adresse])];
			$this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verbinden->starten('admin', self::BROWSER));
		}
		self::assertSame([], $this->kopplungen->alle());
	}

	public function testGuterWegMachtDenBereichZumZiel(): void {
		$this->verbunden();
		self::assertSame(['https://s3.nexthosting.net', '10005-nextcloud-cloud-example-17', 'eu-central', 'nextcloud-backup', false, false],
			array_map(fn (string $n): mixed => $this->ziel['werte'][$n], ['endpunkt', 'bucket', 'region', 'ordner', 'eigenes_netz', 'ohne_tls']));
		$d = $this->uebersicht->daten();
		self::assertSame('verbunden', $d['zustand']);
		self::assertTrue($d['verbindung']['neuer_bereich']);
		self::assertTrue($d['verbindung']['ziel_aktiv']);
		$alles = implode(' ', $this->einstellungen) . self::json($d);
		foreach ([self::TOKEN, self::GEHEIM, self::CODE] as $geheim) {
			self::assertStringNotContainsString($geheim, $alles);
		}
		self::assertSame([], $this->kopplungen->alle());
		self::assertNull($this->merker->wartend());
	}

	public function testVorhandeneSicherungWirdGemeldet(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['neuer_bereich' => false]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertFalse($this->uebersicht->daten()['wartet']['neuer_bereich']);
		$this->klick();
		self::assertFalse($this->uebersicht->daten()['verbindung']['neuer_bereich']);
	}

	public function testFalscherStateSendetNichtsUndAendertNichts(): void {
		$this->starten();
		$vorher = $this->einstellungen;
		$this->anfragen = [];
		foreach ([str_repeat('x', 43), '', 'kurz', "x'; DROP"] as $state) {
			self::assertFalse($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		}
		self::assertSame([], $this->anfragen);
		self::assertSame($vorher, $this->einstellungen);
	}

	public function testDoppelterStateLoestNichtNochEinmalEin(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		$vorher = $this->einstellungen;
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER), 'Doppelklick zeigt das Ergebnis des ersten');
		self::assertSame(['anfrage', 'abholen'], $this->wege());
		self::assertSame($vorher, $this->einstellungen);
	}

	public function testWochenSpaeterMitNeuerSitzungImSelbenBrowser(): void {
		$state = $this->starten();
		$this->jetzt += 30 * 86400;
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$this->klick();
		self::assertSame('verbunden', $this->uebersicht->daten()['zustand']);
	}

	public function testNach60TagenIstDieKopplungVergessen(): void {
		$state = $this->starten();
		$this->jetzt += 60 * 86400;
		self::assertFalse($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
	}

	public function testZweiterKlickVerdraengtDieErsteKopplungNicht(): void {
		$state = $this->starten();
		$this->starten('admin', self::BROWSER, str_repeat('f', 32));
		$this->antworten[] = self::abholenGut();
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		self::assertSame(self::KOPPLUNG, $this->gesendet()['kopplung']);
		self::assertCount(1, $this->kopplungen->alle());
	}

	/** @dataProvider fremdeUmgebung */
	public function testAndererBrowserOderAdminBrauchtEinJa(string $nutzer, string $browser, array $gruende): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, $nutzer, $browser);
		self::assertNull($this->ziel, 'ohne Zustimmung kein Ziel');
		$d = $this->uebersicht->daten();
		self::assertSame('wartet', $d['zustand']);
		self::assertSame([...$gruende, 'konto'], array_column($d['wartet']['gruende'], 'code'));
		self::assertTrue($this->uebersicht->daten($nutzer, $browser)['wartet']['passwort']);
		$this->nhFehler(NexthostingFehler::PASSWORT, fn () => $this->klick($nutzer, $browser));
		self::assertNull($this->ziel);
		self::assertStringNotContainsString(self::GEHEIM, self::json($d) . implode(' ', $this->einstellungen));
		$this->uebernehmen();
		self::assertSame('verbunden', $this->uebersicht->daten()['zustand']);
		self::assertSame(self::GEHEIM, $this->gespeichert[0]['geheimer_schluessel']);
	}

	public static function fremdeUmgebung(): array {
		return [
			'anderer Browser' => ['admin', str_repeat('Z', 43), ['anderer_browser']],
			'Cookie fehlt' => ['admin', '', ['anderer_browser']],
			'anderer Admin' => ['chefin', self::BROWSER, ['anderer_nutzer']],
			'beides' => ['chefin', '', ['anderer_browser', 'anderer_nutzer']],
		];
	}

	public function testStartUeberOccMussBestaetigtWerden(): void {
		$state = $this->starten('', '');
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', '');
		self::assertSame(['anderer_browser', 'konto'], array_column($this->uebersicht->daten()['wartet']['gruende'], 'code'));
		$this->nhFehler(NexthostingFehler::PASSWORT, fn () => $this->klick('admin', ''));
	}

	public function testAblehnenWiderruftDenSchluessel(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', '');
		$this->antworten[] = [200, self::json(['ok' => true, 'getrennt' => true])];
		$this->verbinden->verwerfen();
		self::assertSame('trennen', $this->wege()[2]);
		self::assertSame('Bearer ' . self::TOKEN, $this->anfragen[2]['optionen']['headers']['Authorization']);
		self::assertSame('aus', $this->uebersicht->daten()['zustand']);
		self::assertNull($this->ziel);
	}

	public function testAnderesZielWirdNieStillErsetzt(): void {
		$this->ziel = ['art' => 'sftp', 'werte' => ['server' => 'ssh.example.com'], 'gesetzt' => [], 'fingerabdruck' => '', 'hinweise' => []];
		$vorher = $this->ziel;
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame($vorher, $this->ziel);
		self::assertTrue($this->uebersicht->daten()['wartet']['ersetzt_ziel']);
		$this->nhFehler(NexthostingFehler::PASSWORT, fn () => $this->klick());
		$this->nhFehler(NexthostingFehler::ANDERES_ZIEL, fn () => $this->uebernehmen());
		self::assertSame($vorher, $this->ziel);
		$this->uebernehmen(true);
		self::assertSame('s3', $this->ziel['art']);
	}

	public function testZielDasWaehrendDerProbeEingetragenWirdBleibt(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$anderes = ['art' => 'ordner', 'werte' => ['pfad' => '/mnt/x'], 'gesetzt' => [], 'fingerabdruck' => '', 'hinweise' => []];
		$this->beiProbe = function () use ($anderes): void {
			$this->ziel = $anderes;
		};
		$this->nhFehler(NexthostingFehler::ANDERES_ZIEL, fn () => $this->klick());
		self::assertSame([[], $anderes], [$this->gespeichert, $this->ziel]);
		self::assertNotNull($this->merker->wartend());
		$this->uebernehmen(true);
		self::assertCount(1, $this->gespeichert);
	}

	public function testWaehrendEinesLaufsWartenDieZugangsdaten(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$this->laufOffen = true;
		$this->nhFehler(NexthostingFehler::BELEGT, fn () => $this->klick());
		self::assertSame([[], null], [$this->gespeichert, $this->ziel]);
		self::assertNotNull($this->merker->wartend());
		$this->laufOffen = false;
		$this->klick();
		self::assertSame('verbunden', $this->merker->ergebnis()['code'] ?? null);
	}

	/** Derselbe Bereich desselben Kontos fragt nicht nach; auch dann darf der Schlüssel keinem Lauf weggenommen werden */
	public function testRuecksprungWaehrendEinesLaufs(): void {
		$this->verbunden();
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->laufOffen = true;
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		self::assertSame([[], 'belegt'], [$this->gespeichert, $this->merker->ergebnis()['code'] ?? null]);
		$this->laufOffen = false;
		$this->uebernehmen();
		self::assertCount(1, $this->gespeichert);
	}

	public function testMisslungeneProbeBehaeltDieZugangsdaten(): void {
		$state = $this->starten();
		$this->probeGut = false;
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$this->nhFehler(NexthostingFehler::PRUEFUNG, fn () => $this->klick());
		self::assertNull($this->ziel);
		$d = $this->uebersicht->daten();
		self::assertSame(['wartet', 'pruefung'], [$d['zustand'], $d['ergebnis']['code']]);
		self::assertSame('fehler', $d['wartet']['schritte'][0]['ergebnis']);
		$this->nhFehler(NexthostingFehler::PRUEFUNG, fn () => $this->uebernehmen());
		$this->probeGut = true;
		$this->uebernehmen();
		self::assertSame(self::GEHEIM, $this->gespeichert[0]['geheimer_schluessel']);
	}

	public function testNeuVerbindenMitDemselbenBereichTauschtNurDenSchluessel(): void {
		$this->verbunden();
		$this->ziel['werte']['ordner'] = 'eigener/ordner';
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2', 'neuer_bereich' => false]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame(['SCHLUESSEL2', 'eigener/ordner'], [$this->ziel['werte']['schluessel_id'], $this->ziel['werte']['ordner']]);
		self::assertNotContains('trennen', $this->wege(), 'der Shop hat die alte Verbindung schon ersetzt');
	}

	/** Führt inzwischen eine andere Nextcloud die Sicherung, wird auch derselbe Bereich nicht still zurückgeholt */
	public function testNachDerUebernahmeFragtDasNeueVerbinden(): void {
		$this->verbunden();
		$this->antworten[] = self::standGut(['status' => 'getrennt', 'grund' => 'ersetzt', 'schluessel_gueltig' => false]);
		$this->jetzt += 100000;
		$this->standabfrage->vonHand();
		self::assertTrue($this->uebernahme->ersetzt());
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2', 'neuer_bereich' => false]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame('wartet', $this->uebersicht->daten()['zustand']);
		self::assertNotSame('SCHLUESSEL2', $this->ziel['werte']['schluessel_id']);
		$this->uebernehmen();
		self::assertSame('SCHLUESSEL2', $this->ziel['werte']['schluessel_id']);
		self::assertFalse($this->uebernahme->ersetzt());
	}

	public function testWechselAufAnderenBereichMeldetDieAlteVerbindungAb(): void {
		$this->verbunden();
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['bereich' => '10005-nextcloud-neu-18', 'token' => 'nhs_' . str_repeat('N', 43)]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame('wartet', $this->uebersicht->daten()['zustand']);
		$this->antworten[] = [200, self::json(['ok' => true, 'getrennt' => true])];
		$this->uebernehmen(true);
		$letzte = end($this->anfragen);
		self::assertSame('Bearer ' . self::TOKEN, $letzte['optionen']['headers']['Authorization'], 'abgemeldet wird die alte, nicht die neue');
		self::assertSame('10005-nextcloud-neu-18', $this->ziel['werte']['bucket']);
	}

	/** @dataProvider endgueltig */
	public function testEndgueltigeFehlerBeendenDieKopplung(int $status, string $code): void {
		$state = $this->starten();
		$this->antworten[] = self::fehler($status, $code);
		self::assertTrue($this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER));
		self::assertSame($code, $this->uebersicht->daten()['ergebnis']['code']);
		self::assertSame('aus', $this->uebersicht->daten()['zustand']);
		self::assertNull($this->ziel);
	}

	public static function endgueltig(): array {
		return [[409, 'code_benutzt'], [400, 'code_ungueltig'], [400, 'pruefwert_falsch'], [404, 'kopplung_unbekannt'], [409, 'bereich_unbekannt'], [502, 'speicher_fehler'], [422, 'eingabe']];
	}

	/** @dataProvider neuZustimmen */
	public function testNachNeuerZustimmungGiltDerselbeState(int $status, string $code): void {
		$state = $this->starten();
		$this->antworten[] = self::fehler($status, $code);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$d = $this->uebersicht->daten();
		self::assertSame(['unterwegs', $code], [$d['zustand'], $d['ergebnis']['code']]);
		self::assertStringEndsWith(self::KOPPLUNG, $d['unterwegs']['adresse']);
		self::assertNull($d['unterwegs']['nochmal_ab']);
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, str_repeat('D', 43), 'admin', self::BROWSER);
		$this->klick();
		self::assertSame('verbunden', $this->uebersicht->daten()['zustand']);
	}

	public static function neuZustimmen(): array {
		return [[410, 'code_abgelaufen'], [409, 'kein_speicher'], [409, 'gesperrt'], [409, 'zu_viele_bereiche'], [503, 'ausgeschaltet']];
	}

	public function testAusfallDesSpeichersErlaubtDenselbenCodeNochEinmal(): void {
		$state = $this->starten();
		$this->antworten[] = self::fehler(503, 'speicher_nicht_erreichbar', '30');
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame($this->jetzt + 30, $this->uebersicht->daten()['unterwegs']['nochmal_ab']);
		self::assertStringNotContainsString(self::CODE, implode(' ', $this->einstellungen));
		self::assertSame(30, $this->nhFehler(NexthostingFehler::WARTEN, fn () => $this->verbinden->nochmal('admin'))->warten());
		$this->jetzt += 31;
		$this->antworten[] = self::abholenGut();
		$this->verbinden->nochmal('admin');
		self::assertSame(self::CODE, $this->gesendet()['code']);
		$this->klick();
		self::assertSame('verbunden', $this->uebersicht->daten()['zustand']);
	}

	public function testNochmalUmgehtDieRueckfrageNicht(): void {
		$state = $this->starten();
		$this->antworten[] = self::fehler(503, 'speicher_nicht_erreichbar', '30');
		$this->verbinden->zurueck($state, self::CODE, 'admin', '');
		$this->jetzt += 31;
		$this->antworten[] = self::abholenGut();
		$this->verbinden->nochmal('admin');
		self::assertNull($this->ziel);
		self::assertSame('wartet', $this->uebersicht->daten()['zustand']);
	}

	public function testNach15MinutenIstDerCodeWeg(): void {
		$state = $this->starten();
		$this->antworten[] = self::fehler(503, 'speicher_nicht_erreichbar', '30');
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$this->jetzt += 900;
		$this->nhFehler(NexthostingFehler::UNBEKANNT, fn () => $this->verbinden->nochmal('admin'));
		self::assertSame('unterwegs', $this->uebersicht->daten()['zustand']);
	}

	public function testVerloreneAntwortEndetMitNeuVerbinden(): void {
		$state = $this->starten();
		$this->antworten[] = new \RuntimeException('cURL error 18: transfer closed (see https://…) for https://nexthosting.net/nextcloud-sicherung/abholen');
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame('nicht_erreichbar', $this->uebersicht->daten()['ergebnis']['code']);
		$this->jetzt += 61;
		$this->antworten[] = self::fehler(409, 'code_benutzt');
		$this->nhFehler(NexthostingFehler::CODE_BENUTZT, fn () => $this->verbinden->nochmal('admin'));
		self::assertSame('aus', $this->uebersicht->daten()['zustand']);
	}

	public function testUnerwarteteAusnahmeVerraetNichts(): void {
		$state = $this->starten();
		$this->antworten[] = new \TypeError('Wert ' . self::CODE);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertStringNotContainsString(self::CODE, self::json($this->uebersicht->daten()));
	}

	public function testKaputteZugangsdatenWerdenNichtGespeichert(): void {
		foreach ([['endpunkt' => 'http://s3.nexthosting.net'], ['endpunkt' => 'https://u:p@s3.nexthosting.net'], ['endpunkt' => 'https://s3.nexthosting.net/?x'], ['bereich' => '../x'],
			['access_key' => "A\nB"], ['secret_key' => ''], ['token' => 'x'], ['region' => ['a']], ['pfad_stil' => 'ja'], ['neuer_bereich' => null]] as $falsch) {
			$state = $this->starten();
			$this->antworten[] = self::abholenGut($falsch);
			$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
			self::assertSame('intern', $this->uebersicht->daten()['ergebnis']['code'], self::json($falsch));
			self::assertNull($this->ziel);
			self::assertNull($this->merker->wartend());
			$this->verbinden->abbrechen();
		}
	}

	public function testRueckadresseInAscii(): void {
		$this->rueckadresse = 'https://wölkchen.example/clöud/apps/komplettsicherung/nexthosting/zurueck';
		self::assertSame('https://xn--wlkchen-90a.example/cl%C3%B6ud/apps/komplettsicherung/nexthosting/zurueck', $this->verbinden->rueckadresse());
		$this->rueckadresse = 'http://[fd00::1]:8080/cloud/index.php/apps/komplettsicherung/nexthosting/zurueck';
		self::assertSame($this->rueckadresse, $this->verbinden->rueckadresse());
	}

	public function testKontoMussImmerBestaetigtWerden(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertNull($this->ziel);
		$d = $this->uebersicht->daten('admin', self::BROWSER);
		self::assertSame(['wartet', 'bestaetigen'], [$d['zustand'], $d['ergebnis']['code']]);
		self::assertSame([self::KONTO, false], [$d['wartet']['konto'], $d['wartet']['passwort']]);
		self::assertSame([['code' => 'konto', 'text' => 'Connected to the customer account ' . self::KONTO . '. Is this your account?']], $d['wartet']['gruende']);
		self::assertSame([], $this->gemeldet);
		$this->klick();
		self::assertSame('s3', $this->ziel['art']);
		self::assertSame(self::KONTO, $this->uebersicht->daten()['verbindung']['konto']);
		self::assertSame(['+verbunden'], $this->gemeldet);
	}

	/** @dataProvider falschesKonto */
	public function testFehlendesOderKaputtesKontoWirdGesagt(mixed $konto): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['konto' => $konto]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$w = $this->uebersicht->daten('admin', self::BROWSER)['wartet'];
		self::assertSame([null, false, ['konto_fehlt']], [$w['konto'], $w['passwort'], array_column($w['gruende'], 'code')]);
		self::assertStringContainsString('did not say which customer account', $w['gruende'][0]['text']);
		self::assertNull($this->ziel);
		$this->klick();
		self::assertSame('s3', $this->ziel['art']);
	}

	public static function falschesKonto(): array {
		return ['null' => [null], 'leer' => [''], 'Zahl' => [7], 'Liste' => [['a']], 'zu lang' => [str_repeat('a', 121)], 'Zeilenumbruch' => ["a\nb"], 'nur Leerzeichen' => [' '],
			'Richtungszeichen' => ["er\u{202E}ed.leipsieb@…"], 'Isolat' => ["\u{2066}er…@beispiel.de"], 'Nullbreite' => ["er\u{200B}…@beispiel.de"], 'Zeilentrenner' => ["er\u{2028}x"]];
	}

	public function testLaengstesKonto(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['konto' => str_repeat('ü', 120)]);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame(str_repeat('ü', 120), $this->uebersicht->daten()['wartet']['konto']);
	}

	public function testKlickNurVomSelbenAdminImSelbenBrowser(): void {
		$state = $this->starten();
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		foreach ([['chefin', self::BROWSER], ['admin', str_repeat('Z', 43)], ['admin', ''], ['', self::BROWSER]] as [$nutzer, $browser]) {
			self::assertTrue($this->uebersicht->daten($nutzer, $browser)['wartet']['passwort']);
			$this->nhFehler(NexthostingFehler::PASSWORT, fn () => $this->klick($nutzer, $browser));
		}
		self::assertNull($this->ziel);
	}

	public function testBestaetigtWirdNurWasAngezeigtWurde(): void {
		$state = $this->starten();
		$zweiter = $this->starten('admin', self::BROWSER, str_repeat('f', 32));
		$this->antworten[] = self::abholenGut();
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		$gesehen = $this->uebersicht->daten()['wartet']['id'];
		// Während der Admin noch liest, kommt ein zweiter Rücksprung mit einem fremden Konto
		array_push($this->antworten, self::abholenGut(['bereich' => 'fremd-1', 'konto' => 'fr…@example.com']), [200, self::json(['ok' => true, 'getrennt' => true])]);
		$this->verbinden->zurueck($zweiter, self::CODE, 'admin', self::BROWSER);
		$this->nhFehler(NexthostingFehler::GEAENDERT, fn () => $this->verbinden->bestaetigen($gesehen, 'admin', self::BROWSER));
		$this->nhFehler(NexthostingFehler::GEAENDERT, fn () => $this->verbinden->uebernehmen($gesehen, true));
		$this->nhFehler(NexthostingFehler::GEAENDERT, fn () => $this->verbinden->uebernehmen('', true));
		self::assertNull($this->ziel);
	}

	public function testDerselbeBereichMitAnderemKontoFragtWieder(): void {
		$this->verbunden();
		foreach (['fr…@example.com' => 'konto', '' => 'konto_fehlt'] as $konto => $grund) {
			$state = $this->starten();
			$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2', 'konto' => $konto]);
			$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
			self::assertSame([$grund], array_column($this->uebersicht->daten()['wartet']['gruende'], 'code'));
			self::assertSame('SCHLUESSEL1', $this->ziel['werte']['schluessel_id']);
		}
	}

	public function testNeuerSchluesselMeldetNichtNocheinmal(): void {
		$this->verbunden();
		$state = $this->starten();
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2']);
		$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
		self::assertSame('verbunden', $this->uebersicht->daten()['zustand']);
		self::assertSame([], $this->gemeldet);
	}

	public function testBelegteSperre(): void {
		$this->verbunden();
		$this->gesperrt = true;
		$this->nhFehler(NexthostingFehler::LAEUFT, fn () => $this->verwaltung->trennen());
	}
}
