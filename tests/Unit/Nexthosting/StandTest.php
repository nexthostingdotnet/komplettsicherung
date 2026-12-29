<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Nexthosting\Horcher;
use OCA\Komplettsicherung\Nexthosting\Meldungen;
use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;
use OCA\Komplettsicherung\Notification\Melder;
use OCP\AppFramework\Utility\ITimeFactory;

/** Täglicher Stand: wann gefragt wird, was behalten wird, was gemeldet wird. */
class StandTest extends NexthostingTestfall {
	/** @param array{0: int, 1?: string, 2?: array<string, string>}|\Throwable $antwort */
	private function tag(array|\Throwable $antwort): void {
		$this->jetzt += 100000;
		$this->antworten[] = $antwort;
		$this->standabfrage->wennFaellig();
		self::assertSame([], $this->antworten, 'gefragt');
	}

	public function testOhneVerbindungGehtNichtsHinaus(): void {
		$this->standabfrage->wennFaellig();
		$this->standabfrage->nachFehler();
		$this->nhFehler(NexthostingFehler::NICHT_VERBUNDEN, fn () => $this->standabfrage->vonHand());
		self::assertSame([], $this->anfragen);
	}

	public function testEinmalAmTagZuWechselnderZeit(): void {
		$this->verbunden();
		$this->antworten[] = self::standGut();
		$this->standabfrage->wennFaellig();
		$abstand = $this->merker->stand()['naechster'] - $this->jetzt;
		self::assertGreaterThanOrEqual(79200, $abstand);
		self::assertLessThanOrEqual(93600, $abstand);
		$this->jetzt += 79199;
		$this->standabfrage->wennFaellig();
		self::assertSame(['stand'], $this->wege());
		self::assertSame('GET', $this->anfragen[0]['methode']);
		self::assertArrayNotHasKey('body', $this->anfragen[0]['optionen']);
	}

	public function testVonHandHoechstensJedeMinute(): void {
		$this->verbunden();
		$this->antworten[] = self::standGut();
		$this->standabfrage->vonHand();
		$this->standabfrage->vonHand();
		$this->standabfrage->nachFehler();
		self::assertCount(1, $this->anfragen);
		$this->jetzt += 3600;
		$this->antworten[] = self::standGut();
		$this->standabfrage->nachFehler();
		self::assertCount(2, $this->anfragen);
	}

	public function testStandFuerDieOberflaeche(): void {
		$this->verbunden();
		$this->tag(self::standGut([], ['endet_am' => '2027-02-01T00:00:00Z', 'zahlung_offen_seit' => '2026-12-01']));
		$d = $this->uebersicht->daten();
		self::assertSame(['verbunden', 42, 'aktiv', 1801440000, '2026-12-01'], [$d['zustand'], $d['stand']['belegt'], $d['stand']['vertrag'], $d['stand']['endet_am'], $d['stand']['zahlung_offen_seit']]);
		self::assertSame(['paket' => 1000, 'belegt' => 100, 'papierkorb' => 5, 'frei' => 900], $d['stand']['speicher']);
		self::assertSame(['zahlung_offen', 'endet'], array_column($d['hinweise'], 'code'));
	}

	public function testFremdeAdressenUndFalscheTypenFallenWeg(): void {
		$this->verbunden();
		$this->tag([200, self::json(['ok' => true,
			'verbindung' => ['status' => 'verbunden', 'bereich_vorhanden' => 'ja', 'schluessel_gueltig' => 1, 'belegt_bytes' => -5],
			'speicher' => ['paket_bytes' => '1000', 'belegt_bytes' => 1.5],
			'vertrag' => ['status' => 'aktiv', 'endet_am' => '2027-02-30T00:00:00Z', 'zahlung_offen_seit' => 'gestern'],
			'adressen' => ['vergroessern' => 'https://evil.example/', 'verbindungen' => 'javascript:alert(1)', 'bezahlen' => 'https://nexthosting.net.evil.example/']])]);
		$s = $this->uebersicht->daten()['stand'];
		self::assertSame([null, null, null, null, null], [$s['bereich_vorhanden'], $s['schluessel_gueltig'], $s['belegt'], $s['endet_am'], $s['zahlung_offen_seit']]);
		self::assertSame(['paket' => null, 'belegt' => null, 'papierkorb' => null, 'frei' => null], $s['speicher']);
		self::assertSame(['vergroessern' => null, 'verbindungen' => null, 'bezahlen' => null, 'fortsetzen' => null], $s['adressen']);
		self::assertSame([], $this->gemeldet);
	}

	/** @dataProvider ausfaelle */
	public function testAusfallIstKeinGetrennt(array|\Throwable $antwort): void {
		$this->verbunden();
		$this->tag(self::standGut());
		$this->tag($antwort);
		$d = $this->uebersicht->daten();
		self::assertSame(['verbunden', 42], [$d['zustand'], $d['stand']['belegt']]);
		self::assertSame([], $this->gemeldet);
		self::assertSame([], $d['hinweise']);
		$this->jetzt += 300000;
		self::assertSame(['stand_veraltet'], array_column($this->uebersicht->daten()['hinweise'], 'code'));
	}

	public static function ausfaelle(): array {
		return [
			'keine Verbindung' => [new \RuntimeException('cURL error 7: Failed to connect')],
			'500' => [self::fehler(500, 'intern')],
			'503 ohne JSON' => [[503, 'Wartung']],
			'ausgeschaltet' => [self::fehler(503, 'ausgeschaltet')],
			'Speicher weg' => [self::fehler(503, 'speicher_nicht_erreichbar', '30')],
			'zu oft' => [self::fehler(429, 'zu_oft', '600')],
			'401 ohne unser JSON' => [[401, 'Unauthorized']],
			'kaputt' => [[200, '{']],
			'unbekannter Status' => [self::standGut(['status' => 'vielleicht'])],
		];
	}

	public function testRetryAfterBestimmtDenNaechstenVersuch(): void {
		$this->verbunden();
		$this->tag(self::fehler(429, 'zu_oft', '20000'));
		self::assertGreaterThanOrEqual($this->jetzt + 20000, $this->merker->stand()['naechster']);
	}

	public function testMeldetNurBeimWechsel(): void {
		$this->verbunden();
		$this->tag(self::standGut());
		self::assertSame([], $this->gemeldet);
		$gesperrt = self::standGut(['schluessel_gueltig' => false], ['status' => 'gesperrt', 'zahlung_offen_seit' => '2026-12-01']);
		$this->tag($gesperrt);
		$this->tag($gesperrt);
		$this->tag(self::fehler(500, 'intern'));
		$this->tag($gesperrt);
		self::assertSame(['+vertrag'], $this->gemeldet, 'der ungültige Schlüssel gehört zur Sperre und wird nicht extra gemeldet');
		$this->tag(self::standGut());
		self::assertSame(['+vertrag', '-vertrag'], $this->gemeldet);
	}

	public function testEnddatum(): void {
		$this->verbunden();
		$ende = static fn (string $tag): array => self::standGut([], ['endet_am' => $tag . 'T00:00:00Z']);
		$this->tag($ende('2027-02-01'));
		$this->tag($ende('2027-02-01'));
		$this->tag($ende('2027-03-01'));
		$this->tag(self::standGut());
		self::assertSame(['+ende', '-ende', '+ende', '-ende'], $this->gemeldet);
	}

	public function testPlatzInStufenOhneFlattern(): void {
		$this->verbunden();
		$voll = static fn (int $belegt): array => self::standGut([], [], ['paket_bytes' => 1000, 'belegt_bytes' => $belegt, 'papierkorb_bytes' => 0, 'frei_bytes' => 1000 - $belegt]);
		foreach ([790, 805, 795, 810, 960, 940, 955, 850] as $belegt) {
			$this->tag($voll($belegt));
		}
		self::assertSame(['+platz', '-platz', '+platz', '-platz'], $this->gemeldet);
		$this->tag(self::standGut([], [], null));
		self::assertSame('80', $this->merker->gemeldet()['platz'], 'nicht lesbar ändert nichts');
		$this->tag($voll(700));
		self::assertSame('-platz', end($this->gemeldet));
		self::assertSame('', Meldungen::stufe(900, null), 'Verbrauchstarif hat keine Grenze');
	}

	public function testSchluesselUndBereich(): void {
		$this->verbunden();
		$this->tag(self::standGut(['schluessel_gueltig' => false]));
		$this->tag(self::standGut(['schluessel_gueltig' => null, 'bereich_vorhanden' => null]));
		self::assertSame(['+schluessel'], $this->gemeldet);
		$this->tag(self::standGut(['schluessel_gueltig' => false, 'bereich_vorhanden' => false]));
		self::assertSame(['+schluessel', '-schluessel', '+bereich'], $this->gemeldet);
	}

	/** Lehnt der Speicher den Schlüssel ab, weil im Shop eine andere Nextcloud die Sicherung weiterführt, steht das beim Lauf */
	public function testGrundFuerFehlendeRechte(): void {
		$horcher = new Horcher($this->standabfrage, $this->verwaltung, $this->uebernahme, $this->melder());
		$grund = function (array $verbindung) use ($horcher): ?string {
			$this->jetzt += 100000;
			$this->antworten[] = self::standGut($verbindung);
			$e = new Speicherfehler('rechte', false);
			$horcher->handle($e);
			self::assertSame([], $this->antworten, 'gefragt');
			return $e->grund();
		};
		$this->verbunden();
		self::assertNull($grund([]));
		self::assertNull($grund(['status' => 'getrennt', 'grund' => 'kunde']));
		self::assertSame('anderer_server', $grund(['status' => 'getrennt', 'grund' => 'ersetzt']));
		// Sichert der Kunde inzwischen woandershin, hat der Fehler nichts damit zu tun
		$this->ziel['werte']['bucket'] = 'ein-anderer';
		self::assertNull($grund(['status' => 'getrennt', 'grund' => 'ersetzt']));
	}

	/** Eine Ablehnung am Speicher von Nexthosting wartet nicht auf die nächste Stunde */
	public function testAblehnungFragtSofort(): void {
		$horcher = new Horcher($this->standabfrage, $this->verwaltung, $this->uebernahme, $this->melder());
		$fehler = function (string $code) use ($horcher): ?string {
			$e = new Speicherfehler($code, false);
			$horcher->handle($e);
			return $e->grund();
		};
		$this->verbunden();
		$this->tag(self::standGut());
		$this->jetzt += 61;
		self::assertNull($fehler('verbindung'));
		self::assertCount(1, $this->anfragen, 'kein Grund zur Eile');
		$this->antworten[] = self::standGut();
		self::assertNull($fehler('anmeldung'));
		self::assertNull($fehler('rechte'));
		self::assertCount(2, $this->anfragen, 'höchstens einmal je Minute');
		$this->jetzt += 61;
		$this->antworten[] = self::standGut(['status' => 'getrennt', 'grund' => 'ersetzt']);
		self::assertSame('anderer_server', $fehler('rechte'));
		$this->jetzt += 61;
		self::assertSame('anderer_server', $fehler('rechte'));
		self::assertCount(3, $this->anfragen, 'der Grund ist bekannt');
	}

	/** Lehnt ein anderes Ziel ab, hat das mit Nexthosting nichts zu tun */
	public function testAblehnungAnderswoFragtNichtSofort(): void {
		$this->verbunden();
		$this->tag(self::standGut());
		$this->ziel['werte']['bucket'] = 'ein-anderer';
		$this->jetzt += 61;
		(new Horcher($this->standabfrage, $this->verwaltung, $this->uebernahme, $this->melder()))->handle(new Speicherfehler('rechte', false));
		self::assertCount(1, $this->anfragen);
	}

	public function testGetrenntUndUngueltigesToken(): void {
		$this->verbunden();
		$this->tag(self::standGut(['schluessel_gueltig' => false]));
		$this->tag(self::standGut(['status' => 'getrennt', 'grund' => 'ersetzt', 'schluessel_gueltig' => false]));
		$d = $this->uebersicht->daten();
		self::assertSame(['getrennt', 'ersetzt'], [$d['zustand'], $d['stand']['grund']]);
		self::assertSame(['Another Nextcloud has taken over this backup.'], array_column($d['hinweise'], 'text'));
		$this->tag(self::fehler(401, 'token_ungueltig'));
		self::assertSame(['+schluessel', '+getrennt', '-schluessel'], $this->gemeldet);
		self::assertSame('getrennt', $this->uebersicht->daten()['zustand']);
		self::assertNotNull($this->ziel, 'das Ziel bleibt, bis der Admin entscheidet');
	}

	/** Nach dem Trennen nennt der Shop nur noch Zustand und Grund */
	public function testGetrenntOhneWeitereAngaben(): void {
		$this->verbunden();
		$this->tag([200, self::json(['ok' => true, 'verbindung' => ['status' => 'getrennt', 'grund' => 'kunde'], 'speicher' => null, 'vertrag' => null, 'adressen' => ['verbindungen' => 'https://nexthosting.net/account/nextcloud-verbindungen']])]);
		$d = $this->uebersicht->daten();
		self::assertSame(['getrennt', 'kunde', null, null], [$d['zustand'], $d['stand']['grund'], $d['stand']['vertrag'], $d['stand']['konto']]);
		self::assertSame(['getrennt'], array_column($d['hinweise'], 'code'));
		self::assertSame(['+getrennt'], $this->gemeldet);
	}

	private function melder(): Melder {
		$gemerkt = [];
		$konfig = $this->createStub(Konfig::class);
		$konfig->method('feld')->willReturnCallback(static function () use (&$gemerkt): array {
			return $gemerkt;
		});
		$konfig->method('feldMerken')->willReturnCallback(static function (string $_name, array $wert) use (&$gemerkt): void {
			$gemerkt = $wert;
		});
		$zeit = $this->createStub(ITimeFactory::class);
		$zeit->method('getTime')->willReturnCallback(fn (): int => $this->jetzt);
		return new Melder($this->benachrichtigungen(), $this->gruppen(), $konfig, $zeit);
	}

	/** Ist der Vertrag beendet, steht das schon in einer Benachrichtigung. Bei einer offenen Rechnung oder einem anderen Ziel nennt nur der Lauf die Sperre. */
	public function testGesperrterSpeicherWirdNurEinmalGemeldet(): void {
		$melder = $this->melder();
		$horcher = new Horcher($this->standabfrage, $this->verwaltung, $this->uebernahme, $melder);
		// So wie der Lauf: erst das Ereignis, dann verbuchen
		$lauf = function (?array $antwort) use ($horcher, $melder): array {
			$this->gemeldet = [];
			if ($antwort !== null) {
				$this->jetzt += 100000;
				$this->antworten[] = $antwort;
			}
			$horcher->handle(new Speicherfehler('gesperrt', false));
			self::assertSame([], $this->antworten, 'gefragt');
			$melder->gesperrt();
			return $this->gemeldet;
		};
		$this->verbunden();
		$offen = self::standGut([], ['status' => 'gesperrt', 'zahlung_offen_seit' => '2026-11-01T00:00:00Z']);
		self::assertContains('+gesperrt', $lauf($offen), 'offene Rechnung');
		$ende = $lauf(self::standGut([], ['status' => 'beendet'], null));
		self::assertContains('+vertrag', $ende);
		self::assertContains('-gesperrt', $ende, 'die alte sagt nichts Neues mehr');
		self::assertNotContains('+gesperrt', $ende);
		self::assertNotContains('+gesperrt', $lauf(null), 'auch beim nächsten Lauf nicht');
		$this->ziel['werte']['bucket'] = 'ein-anderer';
		self::assertContains('+gesperrt', $lauf(null), 'dieser Speicher gehört nicht zum Vertrag');
	}

	public function testNeueMailadresseDesKontos(): void {
		$this->verbunden();
		$this->tag(self::standGut(['konto' => 'ne…@beispiel.de']));
		self::assertSame('ne…@beispiel.de', $this->uebersicht->daten()['verbindung']['konto']);
		$this->tag(self::standGut(['konto' => null]));
		$this->tag(self::standGut(['konto' => "x\u{202E}y"]));
		self::assertSame('ne…@beispiel.de', $this->uebersicht->daten()['verbindung']['konto'], 'fehlt es, bleibt das letzte bekannte');
		self::assertSame([], $this->gemeldet);
	}

	public function testVertragBeendet(): void {
		$this->verbunden();
		$this->tag(self::standGut([], ['status' => 'beendet', 'endet_am' => '2026-12-01T00:00:00Z'], null));
		self::assertSame(['+vertrag'], $this->gemeldet);
		self::assertSame(['beendet'], array_column($this->uebersicht->daten()['hinweise'], 'code'));
	}

	/** Nach dem Vertragsende: Datum und Weg zurück, bis es vorbei oder wieder bezahlt ist */
	public function testAufbewahrtNachDemVertragsende(): void {
		$fortsetzen = 'https://nexthosting.net/account/nextcloud-verbindungen/fortsetzen';
		$this->verbunden();
		$bis = $this->jetzt + 30 * 86400;
		$this->tag($this->aufbewahrt($bis, $fortsetzen));
		self::assertSame(['+vertrag'], $this->gemeldet);
		self::assertSame('beendet:' . $bis, $this->merker->gemeldet()['vertrag']);
		$d = $this->uebersicht->daten();
		self::assertSame(['beendet', $bis], [$d['stand']['vertrag'], $d['stand']['aufbewahrt_bis']]);
		self::assertSame([['beendet', 'fehler', $fortsetzen]], array_map(static fn (array $h): array => [$h['code'], $h['art'], $h['adresse']], $d['hinweise']));
		self::assertStringContainsString('are kept until', $d['hinweise'][0]['text']);
		self::assertLessThanOrEqual($this->jetzt + 14400, $this->merker->stand()['naechster'], 'fragt öfter, damit die Meldung nach dem Fortsetzen bald verschwindet');

		$this->tag($this->aufbewahrt($bis, $fortsetzen));
		self::assertSame(['+vertrag'], $this->gemeldet, 'dasselbe Datum wird nicht noch einmal gemeldet');
		$this->tag($this->aufbewahrt($bis + 5 * 86400, $fortsetzen));
		self::assertSame(['+vertrag', '-vertrag', '+vertrag'], $this->gemeldet, 'ein neues Datum ersetzt das alte');

		$this->tag(self::standGut());
		self::assertSame(['+vertrag', '-vertrag', '+vertrag', '-vertrag'], $this->gemeldet, 'fortgesetzt: alles wieder weg');
		self::assertSame([], $this->uebersicht->daten()['hinweise']);
		self::assertNull($this->uebersicht->daten()['stand']['aufbewahrt_bis']);
		self::assertNotNull($this->ziel, 'das Ziel ist noch dasselbe');
	}

	/** Ohne oder mit unbrauchbarem Datum, und wenn es verstrichen ist, nennt die App keine Frist */
	public function testOhneDatumKeineFrist(): void {
		$this->verbunden();
		foreach ([null, 'bald', '2027-02-30T00:00:00Z', 1801440000, gmdate('Y-m-d\TH:i:s\Z', $this->jetzt)] as $wert) {
			$this->tag(self::standGut([], ['status' => 'beendet', 'aufbewahrt_bis' => $wert], null));
			$h = $this->uebersicht->daten()['hinweise'];
			self::assertSame(['beendet', null], [$h[0]['code'], $h[0]['adresse']]);
			self::assertStringNotContainsString('kept', $h[0]['text']);
			self::assertSame('beendet', $this->merker->gemeldet()['vertrag']);
		}
		self::assertSame(['+vertrag'], $this->gemeldet);
		$this->tag($this->aufbewahrt($this->jetzt + 90000, 'https://evil.example/'));
		self::assertNull($this->uebersicht->daten()['hinweise'][0]['adresse'], 'fremde Adressen fallen weg');
		$this->jetzt += 90000;
		self::assertStringNotContainsString('kept', $this->uebersicht->daten()['hinweise'][0]['text'], 'keine Antwort seitdem, Datum vorbei');
	}

	/** Ein laufender Vertrag hat keine Aufbewahrung, auch wenn ein Datum mitkommt */
	public function testDatumBeiLaufendemVertragZaehltNicht(): void {
		$this->verbunden();
		$this->tag(self::standGut([], ['status' => 'aktiv', 'aufbewahrt_bis' => '2027-02-01T00:00:00Z']));
		self::assertNull($this->uebersicht->daten()['stand']['aufbewahrt_bis']);
		self::assertSame([], $this->gemeldet);
	}

	/** Endgültig gelöscht: Dann darf niemand sagen, die Sicherungen blieben */
	public function testNachDemLoeschen(): void {
		$this->verbunden();
		$this->tag($this->aufbewahrt($this->jetzt + 90000, null));
		$this->tag([200, self::json(['ok' => true, 'verbindung' => ['status' => 'getrennt', 'grund' => 'speicher'], 'speicher' => null, 'vertrag' => null, 'adressen' => []])]);
		self::assertSame(['+vertrag', '+getrennt', '-vertrag'], $this->gemeldet);
		self::assertSame('speicher', $this->merker->gemeldet()['getrennt']);
		self::assertStringContainsString('no longer exists', $this->uebersicht->daten()['hinweise'][0]['text']);
	}

	/** Kurz nach Mitternacht in Deutschland ist es in UTC noch gestern. Überall steht der Tag aus Mail und Kundenbereich */
	public function testDatumNachDeutscherZeit(): void {
		$this->verbunden();
		$this->tag($this->aufbewahrt((int)strtotime('2099-01-31T23:30:00Z'), null));
		self::assertStringContainsString('kept until 2099-02-01 and', $this->uebersicht->daten()['hinweise'][0]['text']);
		$this->tag(self::standGut([], ['endet_am' => '2099-06-30T22:00:00Z']));
		self::assertStringContainsString('ends on 2099-07-01.', $this->uebersicht->daten()['hinweise'][0]['text']);
	}

	private function aufbewahrt(int $bis, ?string $fortsetzen): array {
		$a = self::standGut(['schluessel_gueltig' => false], ['status' => 'beendet', 'endet_am' => null, 'aufbewahrt_bis' => gmdate('Y-m-d\TH:i:s\Z', $bis)]);
		$daten = json_decode($a[1], true);
		$daten['adressen']['fortsetzen'] = $fortsetzen;
		return [200, self::json($daten)];
	}

	public function testInzwischenGetrenntLegtNichtsAb(): void {
		$this->verbunden();
		$v = $this->merker->verbindung();
		$this->antworten[] = self::standGut();
		$v['id'] = 'andere';
		$abfragen = new \ReflectionMethod($this->standabfrage, 'abfragen');
		$abfragen->invoke($this->standabfrage, $v);
		self::assertSame(0, $this->merker->stand()['abgerufen']);
	}
}
