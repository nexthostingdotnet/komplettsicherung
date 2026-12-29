<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Controller\SpeicherController;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Nexthosting\Verwaltung;
use OCA\Komplettsicherung\Oberflaeche\Einrichtung;
use OCA\Komplettsicherung\Oberflaeche\Lage;
use OCA\Komplettsicherung\Oberflaeche\Speicherwechsel;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Einrichten, wechseln, verbinden und trennen, wie die Oberfläche es ruft */
final class SpeicherwechselTest extends Oberflaechentest {
	private function wechsel(): Speicherwechsel {
		return $this->dienst(Speicherwechsel::class);
	}

	private function einrichtung(): Einrichtung {
		return $this->dienst(Einrichtung::class);
	}

	private function lage(): array {
		return json_decode(json_encode($this->dienst(Lage::class)->daten(), JSON_THROW_ON_ERROR), true);
	}

	public function testErsteEinrichtungFragtZweiVerschiedeneGruppen(): void {
		self::assertSame([null, false, false, []], [$this->lage()['ziel'], $this->lage()['eingerichtet'], $this->lage()['passt'], $this->lage()['fragen']]);
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		self::assertSame([true, null, false], [$r['gut'], $r['gefunden'], $r['leer']]);
		self::assertMatchesRegularExpression('/\A([A-Z0-9]{5}-){7}[A-Z0-9]{5}\z/', (string)$r['schluessel']);
		self::assertSame('a', $this->gewaehlt);
		self::assertStringNotContainsString((string)$r['schluessel'], json_encode($this->einstellungen, JSON_THROW_ON_ERROR));

		$l = $this->lage();
		self::assertSame([true, true, 'Ordner', 'ordner'], [$l['eingerichtet'], $l['passt'], $l['ziel']['titel'], $l['ziel']['art']]);
		$fragen = $l['fragen'];
		self::assertCount(2, array_unique($fragen));
		self::assertSame($fragen, array_values(array_filter(range(1, 8), static fn (int $n): bool => in_array($n, $fragen, true))), 'aufsteigend');

		$gruppen = explode('-', (string)$r['schluessel']);
		foreach ([[], [$fragen[0] => $gruppen[$fragen[0] - 1]], [$fragen[1] => $gruppen[$fragen[1] - 1]], [$fragen[0] => ['x'], $fragen[1] => 5]] as $halb) {
			self::assertFalse($this->einrichtung()->bestaetigen($halb));
			self::assertSame($fragen, $this->einrichtung()->fragen(), 'nichts verbraucht');
		}
		self::assertTrue($this->bestaetige((string)$r['schluessel']));
		self::assertSame([], $this->einrichtung()->fragen());
		self::assertTrue($this->dienst(AblageDienst::class)->bestaetigt());
	}

	public function testNichtsGeaendertWennDiePruefungScheitert(): void {
		$this->speicher('a')->voll = true;
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		self::assertSame([false, null, 'voll'], [$r['gut'], $r['schluessel'], $r['schritte'][0]['code']]);
		self::assertSame([null, false], [$this->gewaehlt, $this->dienst(AblageDienst::class)->eingerichtet()]);
	}

	public function testWechselZuLeeremSpeicherErstNachRueckfrage(): void {
		$alt = (string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel'];
		self::assertTrue($this->bestaetige($alt));
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'b'], false);
		self::assertSame([true, true, null, 'a'], [$r['gut'], $r['leer'], $r['schluessel'], $this->gewaehlt]);
		self::assertSame([], $this->speicher('b')->dateien, 'nur ausprobiert');
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'b'], true);
		self::assertNotNull($r['schluessel']);
		self::assertSame('b', $this->gewaehlt);
		self::assertCount(2, $this->einrichtung()->fragen(), 'neuer Schlüssel, neue Bestätigung');
	}

	/** Beide schreiben kopf.json: Der Lauf legte sonst den Stand von vorher zurück. */
	public function testPasswortWartetAufDenLauf(): void {
		$schluessel = (string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel'];
		self::assertTrue($this->bestaetige($schluessel));
		$this->dienst(Laufdienst::class)->sichern('occ');
		foreach (['ein langes Passwort', null] as $p) {
			$r = $this->dienst(SpeicherController::class)->passwort($p);
			self::assertSame([409, LaufFehler::BELEGT], [$r->getStatus(), json_decode($r->render(), true)['fehler']]);
		}
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame(200, $this->dienst(SpeicherController::class)->passwort('ein langes Passwort')->getStatus());
		self::assertTrue($this->lage()['passwort']);
		self::assertSame(200, $this->dienst(SpeicherController::class)->passwort(null)->getStatus());
		self::assertFalse($this->lage()['passwort']);
	}

	public function testZurueckZumEigenenAltenSpeicherUndFremdeSicherung(): void {
		$schluessel = (string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel'];
		self::assertTrue($this->bestaetige($schluessel));
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		self::assertSame([true, null, null, false], [$r['gut'], $r['schluessel'], $r['gefunden'], $r['leer']], 'neue Zugangsdaten für denselben Ort');
		self::assertSame([], $this->einrichtung()->fragen());

		// Eine andere Nextcloud findet diese Sicherung
		$this->dienst(AblageDienst::class)->passwortSetzen('ein langes Passwort');
		$this->wechsel()->trennen();
		self::assertSame([null, false, []], [$this->gewaehlt, $this->dienst(AblageDienst::class)->eingerichtet(), $this->einrichtung()->fragen()]);
		$r = $this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		self::assertSame(['angelegt' => $this->jetzt, 'passwort' => true], $r['gefunden']);
		self::assertNull($this->gewaehlt);
		foreach ([['AAAAA-' . substr($schluessel, 6), false], ['falsches Passwort', true]] as [$geheim, $passwort]) {
			try {
				$this->wechsel()->verbinden($geheim, $passwort, 'ordner', ['pfad' => 'a']);
				self::fail('verbunden');
			} catch (AblageFehler $e) {
				self::assertSame(AblageFehler::SCHLUESSEL, $e->getMessage());
			}
			self::assertNull($this->gewaehlt);
		}
		$this->wechsel()->verbinden('ein langes Passwort', true, 'ordner', ['pfad' => 'a']);
		self::assertSame(['a', true, []], [$this->gewaehlt, $this->einrichtung()->passt(), $this->einrichtung()->fragen()]);
	}

	/** „Mit Nexthosting verbinden“ trägt den Speicher selbst ein, die Oberfläche macht dann dort weiter. */
	public function testVonAussenEingetragenerSpeicher(): void {
		$this->gewaehlt = 'nh';
		self::assertSame(['gefunden' => null, 'leer' => true], $this->wechsel()->erkennen());
		self::assertTrue($this->bestaetige($this->wechsel()->anlegen()));
		self::assertSame(['gefunden' => null, 'leer' => false], $this->wechsel()->erkennen());

		$this->gewaehlt = 'anderer';
		self::assertFalse($this->einrichtung()->passt());
		self::assertSame(['gefunden' => null, 'leer' => true], $this->wechsel()->erkennen());
		$this->gewaehlt = 'nh';
		self::assertTrue($this->einrichtung()->passt());
	}

	public function testNichtsWaehrendEinesLaufs(): void {
		self::assertTrue($this->bestaetige((string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel']));
		$this->sicherungVormerken();
		$w = $this->wechsel();
		foreach ([static fn () => $w->einrichten('ordner', ['pfad' => 'b'], true), $w->anlegen(...), $w->schluesselNeu(...), $w->trennen(...), static fn () => $w->verbinden('x', true, null, null)] as $f) {
			try {
				$f();
				self::fail('erlaubt');
			} catch (LaufFehler $e) {
				self::assertSame(LaufFehler::BELEGT, $e->getMessage());
			}
		}
		$l = $this->lage();
		self::assertSame(['sichern', 'hand'], [$l['offen']['aufgabe'], $l['offen']['ausloeser']]);
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$l = $this->lage();
		self::assertNull($l['offen']);
		self::assertSame(['fertig', [], null], [$l['laeufe'][0]['zustand'], $l['laeufe'][0]['hinweis_texte'], $l['laeufe'][0]['fehler_text']]);
		$alt = $w->schluesselNeu();
		self::assertCount(2, $this->einrichtung()->fragen());
		self::assertTrue($this->bestaetige($alt));
	}

	/** Eine wartende oder abgebrochene Rückholung der ganzen Nextcloud braucht den Speicher noch. */
	public function testNichtsWaehrendEinerGanzenRueckholung(): void {
		self::assertTrue($this->bestaetige((string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel']));
		$lage = ['wartet' => true, 'arbeitet' => false, 'zustand' => ''];
		$ganz = $this->createStub(Auftraege::class);
		$ganz->method('lage')->willReturnCallback(static function () use (&$lage): array {
			return $lage ?? throw new GanzFehler(GanzFehler::PROTOKOLL);
		});
		$this->neuerProzess();
		$this->setzen(Auftraege::class, $ganz);
		$gesperrt = function (): bool {
			try {
				$this->wechsel()->schluesselNeu();
				return false;
			} catch (LaufFehler $e) {
				self::assertSame(LaufFehler::BELEGT, $e->getMessage());
				return true;
			}
		};
		self::assertTrue($gesperrt());
		$lage = ['wartet' => false, 'arbeitet' => true, 'zustand' => ''];
		self::assertTrue($gesperrt());
		$lage = ['wartet' => false, 'arbeitet' => false, 'zustand' => Umschalter::VORBEREITEN];
		self::assertTrue($gesperrt());
		$lage = ['wartet' => false, 'arbeitet' => false, 'zustand' => Umschalter::FERTIG];
		self::assertFalse($gesperrt());
		$lage = null;
		$this->wechsel()->trennen();
		self::assertNull($this->gewaehlt, 'ein unlesbares Protokoll hält das Trennen nicht auf');
	}

	/** Danach kennt hier niemand mehr den Zugang; beim Anbieter darf er nicht weiter gelten. */
	public function testTrennenWiderruftDenWartendenZugang(): void {
		$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		$wartend = ['id' => 'x', 'zugang' => ['bereich' => 'b']];
		$ablauf = [];
		$nh = $this->createStub(Verwaltung::class);
		$nh->method('wartend')->willReturn($wartend);
		$nh->method('widerrufen')->willReturnCallback(function (array $v) use (&$ablauf, $wartend): void {
			self::assertSame($wartend, $v);
			$ablauf[] = $this->gewaehlt;
		});
		$this->neuerProzess();
		$this->setzen(Verwaltung::class, $nh);
		$this->wechsel()->trennen();
		self::assertSame([null], $ablauf, 'erst vergessen, dann melden');
	}

	/** Stände im alten Speicher sind nach dem Wechsel weder die letzte Sicherung noch verschwunden. */
	public function testWechselLaesstDieAltenStaendeZurueck(): void {
		self::assertTrue($this->bestaetige((string)$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false)['schluessel']));
		$this->sicherungVormerken();
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertCount(1, $this->dienst(Laufablage::class)->bekannteStaende());
		$this->jetzt += 3600;
		$this->wechsel()->einrichten('ordner', ['pfad' => 'a'], false);
		self::assertCount(1, $this->dienst(Laufablage::class)->bekannteStaende(), 'derselbe Ort: nichts vergessen');
		self::assertTrue($this->bestaetige((string)$this->wechsel()->einrichten('ordner', ['pfad' => 'b'], true)['schluessel']));
		self::assertSame([], $this->dienst(Laufablage::class)->bekannteStaende());
		self::assertSame($this->jetzt, $this->lage()['speicher_seit']);
		self::assertCount(1, $this->lage()['laeufe'], 'der Verlauf bleibt');
	}

	public function testSpeicherNichtErreichbar(): void {
		$this->speicher('a')->fehler = ZielFehler::ANMELDUNG;
		$this->speicher('a')->fehlerZahl = 99;
		$this->gewaehlt = 'a';
		$this->expectExceptionMessage(ZielFehler::ANMELDUNG);
		$this->wechsel()->erkennen();
	}

	public function testHindernisUndFehlertexteInDerLage(): void {
		$this->system['objectstore'] = ['class' => 'S3'];
		self::assertSame('objektspeicher', $this->lage()['hindernis']['code']);
		unset($this->system['objectstore']);
		self::assertNull($this->lage()['hindernis']);
	}
}
