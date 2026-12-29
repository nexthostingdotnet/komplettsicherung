<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Wiederholer;
use OCA\Komplettsicherung\Controller\GanzController;
use OCA\Komplettsicherung\Controller\LageController;
use OCA\Komplettsicherung\Controller\SeiteController;
use OCA\Komplettsicherung\Controller\SicherungController;
use OCA\Komplettsicherung\Controller\SpeicherController;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Oberflaeche\Antworter;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/** Zugriffsregeln aller Endpunkte und ganze Wege durch die Controller */
final class ControllerTest extends Oberflaechentest {
	public function testZugriffsregeln(): void {
		$streng = $einfach = $gebremst = $begrenzt = $ohneCsrf = $wege = [];
		foreach ([SeiteController::class, LageController::class, SpeicherController::class, SicherungController::class, GanzController::class] as $klasse) {
			foreach ((new \ReflectionClass($klasse))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				if ($m->class !== $klasse || $m->isConstructor()) {
					continue;
				}
				$route = $m->getAttributes(FrontpageRoute::class);
				self::assertCount(1, $route, $m->getName());
				foreach ([NoAdminRequired::class, PublicPage::class, AuthorizedAdminSetting::class] as $verboten) {
					self::assertSame([], $m->getAttributes($verboten), $m->getName());
				}
				$weg = $route[0]->newInstance();
				$name = $weg->getVerb() . ' ' . $weg->getUrl();
				$wege[] = $name;
				$pw = $m->getAttributes(PasswordConfirmationRequired::class);
				if ($pw !== []) {
					$pw[0]->newInstance()->getStrict() ? $streng[] = $name : $einfach[] = $name;
				}
				if ($m->getAttributes(BruteForceProtection::class) !== []) {
					$gebremst[] = $name;
				}
				if ($m->getAttributes(UserRateLimit::class) !== []) {
					$begrenzt[] = $name;
				}
				if ($m->getAttributes(NoCSRFRequired::class) !== []) {
					$ohneCsrf[] = $name;
				}
			}
		}
		self::assertSame($wege, array_unique($wege));
		self::assertSame(['GET /'], $ohneCsrf);
		self::assertSame(['PUT /api/einstellungen'], $einfach);
		self::assertSame(['POST /api/speicher/verbinden', 'POST /api/schluessel/bestaetigen'], $gebremst);
		self::assertSame(['POST /api/speicher/hostschluessel', 'POST /api/speicher/pruefen'], $begrenzt);
		self::assertSame(['POST /api/einstellungen/senken', 'POST /api/speicher/einrichten', 'POST /api/speicher/anlegen', 'POST /api/speicher/verbinden', 'POST /api/speicher/weiterfuehren', 'POST /api/speicher/trennen',
			'POST /api/schluessel/neu', 'POST /api/schluessel/passwort', 'POST /api/staende/holen',
			'POST /api/ganz/starten', 'POST /api/ganz/fortsetzen', 'POST /api/ganz/zurueck', 'POST /api/ganz/aufraeumen'], $streng);
	}

	/** @return array<array-key, mixed> */
	private static function json(JSONResponse $r, int $status = 200): array {
		self::assertSame($status, $r->getStatus(), (string)$r->render());
		return json_decode($r->render(), true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param array<string, mixed> $eingaben */
	private function anfrage(array $eingaben = []): IRequest {
		$r = $this->createStub(IRequest::class);
		$r->method('getParams')->willReturn($eingaben);
		return $r;
	}

	public function testVonDerEinrichtungBisZurDatei(): void {
		$this->datei('alice/files/Fotos/Meer.jpg', 'blau');
		$this->datei("alice/files/\xFC.txt", 'alt');
		$this->setzen(IRequest::class, $this->anfrage(['zeitplan_an' => true, 'uhrzeit' => '03:30', 'aufbewahren_tage' => 9999]));
		$speicher = $this->dienst(SpeicherController::class);

		self::assertSame(['pfad' => 'Pflicht'], self::json($speicher->einrichten('ordner', []), 422)['felder']);
		$r = $speicher->einrichten('ordner', ['pfad' => 'a']);
		// getHeaders() braucht eine laufende Nextcloud
		self::assertSame('no-store', (new \ReflectionProperty(Response::class, 'headers'))->getValue($r)['Cache-Control'] ?? '');
		$schluessel = self::json($r)['schluessel'];
		self::assertCount(1, self::json($speicher->arten())['arten']);

		$fragen = self::json($this->dienst(LageController::class)->lage())['lage']['fragen'];
		$falsch = $speicher->bestaetigen(array_fill_keys($fragen, 'AAAAA'));
		self::assertTrue($falsch->isThrottled());
		self::assertFalse(self::json($falsch)['richtig']);
		$gruppen = explode('-', $schluessel);
		$richtig = $speicher->bestaetigen([$fragen[0] => $gruppen[$fragen[0] - 1], $fragen[1] => $gruppen[$fragen[1] - 1]]);
		self::assertFalse($richtig->isThrottled());
		self::assertSame([true, []], [self::json($richtig)['richtig'], self::json($richtig)['lage']['fragen']]);

		$konfig = self::json($this->dienst(LageController::class)->einstellungen())['lage']['konfig'];
		self::assertSame([true, '03:30', 366], [$konfig['zeitplan_an'], $konfig['uhrzeit'], $konfig['aufbewahren']['tage']]);
		self::assertTrue(self::json($this->dienst(LageController::class)->fertig())['lage']['fertig']);

		$sicherung = $this->dienst(SicherungController::class);
		self::assertSame('sichern', self::json($sicherung->starten())['lage']['offen']['aufgabe']);
		self::assertSame(LaufFehler::BELEGT, self::json($sicherung->starten(), 409)['fehler']);
		self::assertSame('fertig', self::json($sicherung->weiter())['lage']['laeufe'][0]['zustand'], 'ohne Cron treibt die Seite an');

		$staende = self::json($sicherung->staende())['staende'];
		self::assertCount(1, $staende);
		$id = $staende[0]['id'];
		$ordner = self::json($sicherung->ordner($id, 'daten/alice/files'))['eintraege'];
		self::assertSame([['Fotos', 'daten/alice/files/Fotos'], ['?.txt', 'base64:' . base64_encode("daten/alice/files/\xFC.txt")]], array_map(static fn (array $e): array => [$e['name'], $e['pfad']], $ordner));
		self::assertSame(['daten/alice/files/Fotos/Meer.jpg'], array_column(self::json($sicherung->suche($id, 'meer', 'daten'))['treffer'], 'pfad'));
		self::assertSame('begriff', self::json($sicherung->suche($id, '', 'daten'), 400)['fehler']);
		self::assertSame('auftrag', self::json($sicherung->holen($id, ['daten/alice'], 'woanders'), 400)['fehler']);
		self::assertSame('nutzer_unbekannt', self::json($sicherung->holen($id, ['daten/alice/files'], 'neu'), 400)['fehler']);
		self::assertSame(AblageFehler::BLOCK_FEHLT, self::json($sicherung->ordner('gibtesnicht'), 409)['fehler']);

		self::assertTrue(self::json($speicher->pruefen())['gut']);
		self::assertTrue(self::json($speicher->laden())['fertig']);
		$raten = $speicher->verbinden('falsch', true);
		self::assertTrue($raten->isThrottled());
		self::assertSame(AblageFehler::SCHLUESSEL, self::json($raten, 409)['fehler']);
		self::assertNull(self::json($speicher->trennen())['lage']['ziel']);
	}

	public function testEineAndereNextcloudFuehrtDieSicherung(): void {
		$this->setzen(IRequest::class, $this->anfrage());
		$speicher = $this->dienst(SpeicherController::class);
		$this->bestaetige(self::json($speicher->einrichten('ordner', ['pfad' => 'a']))['schluessel']);
		$lage = fn (): array => self::json($this->dienst(LageController::class)->lage())['lage'];
		self::assertNull($lage()['fuehrung']);
		// Ohne die eigene Kennung ist es ein anderer Server
		foreach (glob($this->daten . '/appdata_*/komplettsicherung/server.id') ?: [] as $d) {
			unlink($d);
		}
		$this->neuerProzess();
		$f = $lage()['fuehrung'];
		self::assertFalse($f['getrennt']);
		self::assertStringContainsString((string)gethostname(), $f['text']);
		self::assertStringContainsString((string)gethostname(), $f['folgen']);
		self::assertSame(AblageFehler::ANDERER_SERVER, self::json($this->dienst(SicherungController::class)->starten(), 409)['fehler']);
		self::assertNull($lage()['offen'], 'kein Lauf, der ohnehin scheitern muss');

		// Der andere sichert gerade
		$sperre = json_encode(['marke' => str_repeat('f', 32), 'zeit' => $this->jetzt, 'bis' => $this->jetzt + 1800], JSON_THROW_ON_ERROR);
		$this->speicher('a')->dateien[Namen::SPERRE] = $sperre;
		// Eine Seite, die den gesehenen Besitzer nicht mitschickt, übernimmt nichts
		self::assertSame('besitzstand_fehlt', self::json($this->dienst(SpeicherController::class)->weiterfuehren(), 400)['fehler']);
		self::assertSame(AblageFehler::BELEGT, self::json($this->dienst(SpeicherController::class)->weiterfuehren('falsch'), 409)['fehler']);
		$antwort = self::json($this->dienst(SpeicherController::class)->weiterfuehren($f['besitzstand']), 409);
		self::assertSame(AblageFehler::BELEGT, $antwort['fehler']);
		self::assertStringContainsString('30 minutes', $antwort['text']);
		self::assertNotNull($lage()['fuehrung']);

		unset($this->speicher('a')->dateien[Namen::SPERRE]);
		self::assertSame(AblageFehler::BESITZER_GEAENDERT, self::json($this->dienst(SpeicherController::class)->weiterfuehren('falsch'), 409)['fehler']);
		self::assertNotNull($lage()['fuehrung']);
		self::assertNull(self::json($this->dienst(SpeicherController::class)->weiterfuehren($f['besitzstand']))['lage']['fuehrung']);
		self::assertSame('sichern', self::json($this->dienst(SicherungController::class)->starten())['lage']['offen']['aufgabe']);
	}

	/** Nach einer Rückholung steht da, wie es mit den Sicherungen weitergeht, solange es stimmt. */
	public function testNachDerRueckholung(): void {
		$this->setzen(IRequest::class, $this->anfrage());
		$this->bestaetige(self::json($this->dienst(SpeicherController::class)->einrichten('ordner', ['pfad' => 'a']))['schluessel']);
		$danach = function (string $zustand, bool $besitz): string {
			$p = new Protokoll($this->daten);
			$p->sperren();
			$p->anfangen(['zustand' => $zustand, 'besitz' => $besitz, 'begonnen' => $this->jetzt - 60]);
			$p->freigeben();
			return self::json($this->dienst(LageController::class)->lage())['lage']['ganz']['danach'];
		};
		self::assertStringContainsString('Backups continue', $danach(Umschalter::FERTIG, true));
		self::assertSame('', $danach(Umschalter::ZURUECKGENOMMEN, true));
		self::assertSame('', $danach(Umschalter::FERTIG, false), 'die Ablage ist schon übernommen');
		self::json($this->dienst(SicherungController::class)->starten());
		self::json($this->dienst(SicherungController::class)->weiter());
		self::assertSame('', $danach(Umschalter::FERTIG, true), 'es wurde schon wieder gesichert');
		foreach (glob($this->daten . '/appdata_*/komplettsicherung/server.id') ?: [] as $d) {
			unlink($d);
		}
		$this->neuerProzess();
		self::assertStringContainsString('counts as a new server', $danach(Umschalter::FERTIG, false));
		self::assertSame('', $danach(Umschalter::FERTIG, true), 'danach hat ein anderer übernommen');
	}

	/** Sonst löschte die nächste Sicherung alte Stände, ohne dass jemand das Passwort eingibt. */
	public function testWenigerSchutzNurMitPasswortUndMeldung(): void {
		$gemeldet = [];
		$rufen = function (string $weg, array $werte) use (&$gemeldet): JSONResponse {
			$this->neuerProzess();
			$this->setzen(IRequest::class, $this->anfrage($werte));
			$this->setzen(IManager::class, $this->benachrichtigungen($gemeldet));
			return $this->dienst(LageController::class)->$weg();
		};
		$gut = ['zeitplan_an' => true, 'uhrzeit' => '02:00', 'aufbewahren_tage' => 14, 'aufbewahren_wochen' => 4, 'aufbewahren_monate' => 12, 'nur_anhaengen' => true];
		self::json($rufen('einstellungen', $gut));
		$soll = self::json($this->dienst(LageController::class)->lage())['lage']['konfig'];
		foreach ([['aufbewahren_tage' => 1], ['aufbewahren_tage' => -5], ['aufbewahren_wochen' => 0], ['aufbewahren_monate' => '11'], ['zeitplan_an' => false], ['nur_anhaengen' => false]] as $weniger) {
			self::assertSame('schutz_sinkt', self::json($rufen('einstellungen', $weniger + $gut), 400)['fehler'], json_encode($weniger, JSON_THROW_ON_ERROR));
		}
		self::assertSame($soll, self::json($this->dienst(LageController::class)->lage())['lage']['konfig'], 'nichts davon gespeichert');
		self::assertSame([], $gemeldet);

		self::json($rufen('senken', ['aufbewahren_tage' => 1, 'aufbewahren_wochen' => 0, 'aufbewahren_monate' => 0]));
		self::json($rufen('senken', ['zeitplan_an' => false, 'nur_anhaengen' => false]));
		self::assertCount(2, $gemeldet, 'auch die zweite Senkung gleich danach');
		self::assertSame([['tage' => 1, 'wochen' => 0, 'monate' => 0], false, false],
			[array_intersect_key($gemeldet[1], ['tage' => 1, 'wochen' => 1, 'monate' => 1]), $gemeldet[1]['zeitplan'], $gemeldet[1]['nur_anhaengen']]);
		self::json($rufen('senken', $gut));
		self::json($rufen('einstellungen', ['aufbewahren_tage' => 9999] + $gut));
		self::assertCount(2, $gemeldet, 'mehr Schutz meldet niemand');
	}

	/** @param list<array<string, mixed>> $gemeldet */
	private function benachrichtigungen(array &$gemeldet): IManager {
		$admin = $this->createStub(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$gruppe = $this->createStub(IGroup::class);
		$gruppe->method('getUsers')->willReturn([$admin]);
		$gruppen = $this->createStub(IGroupManager::class);
		$gruppen->method('get')->willReturn($gruppe);
		$this->setzen(IGroupManager::class, $gruppen);
		$m = $this->createStub(IManager::class);
		$m->method('createNotification')->willReturnCallback(function () use (&$gemeldet): INotification {
			$n = $this->createStub(INotification::class);
			foreach (['setApp', 'setUser', 'setDateTime', 'setObject'] as $f) {
				$n->method($f)->willReturnSelf();
			}
			$n->method('setSubject')->willReturnCallback(static function (string $_art, array $p) use ($n, &$gemeldet): INotification {
				$gemeldet[] = $p;
				return $n;
			});
			return $n;
		});
		return $m;
	}

	/** Hängt der Speicher, gibt ein lesender Aufruf nach Sekunden auf, statt PHP-Prozesse mit Wiederholungen zu belegen. */
	public function testLesendeAufrufeGebenFruehAuf(): void {
		$this->setzen(IRequest::class, $this->anfrage());
		$this->bestaetige(self::json($this->dienst(SpeicherController::class)->einrichten('ordner', ['pfad' => 'a']))['schluessel']);
		$gewartet = 0.0;
		$wiederholer = new Wiederholer(static function (float $s) use (&$gewartet): void {
			$gewartet += $s;
		});
		$rest = new \ReflectionProperty(Wiederholer::class, 'rest');
		$dabei = null;
		$staende = $this->createStub(Staende::class);
		$staende->method('liste')->willReturnCallback(static function () use ($wiederholer, $rest, &$dabei): array {
			$dabei = ($rest->getValue($wiederholer) ?? static fn (): float => INF)();
			return $wiederholer->mit(static fn () => throw new ZielFehler(ZielFehler::VERBINDUNG));
		});
		$this->neuerProzess();
		$this->setzen(IRequest::class, $this->anfrage());
		$this->setzen(Wiederholer::class, $wiederholer);
		$this->setzen(Staende::class, $staende);
		self::assertSame(ZielFehler::VERBINDUNG, self::json($this->dienst(SicherungController::class)->staende(), 409)['fehler']);
		self::assertLessThanOrEqual(10.0, $dabei);
		self::assertLessThan(20.0, $gewartet, 'die Attrappe lässt die Uhr nicht vorrücken; ohne Grenze wären es über 30 s');
		self::assertNull($rest->getValue($wiederholer), 'gilt nur für diesen Aufruf');
	}

	public function testMitCronArbeitetKeineAnfrage(): void {
		$this->einstellungen['core/backgroundjobs_mode'] = 'cron';
		$laeufe = $this->createMock(Laufdienst::class);
		$laeufe->method('uebersicht')->willReturn(['offen' => null, 'arbeitet' => false, 'laeufe' => [], 'naechster' => null, 'letzte_gute' => 0, 'pruefung' => [], 'speicher' => []]);
		$laeufe->expects(self::never())->method('weiter');
		$this->setzen(Laufdienst::class, $laeufe);
		self::json($this->dienst(SicherungController::class)->weiter());
	}

	public function testFehlerVerratenNichts(): void {
		$protokoll = $this->createMock(LoggerInterface::class);
		$protokoll->expects(self::once())->method('error')->with(self::anything(), self::callback(static fn (array $w): bool => !str_contains(json_encode($w, JSON_THROW_ON_ERROR), 'hunter2')));
		$this->setzen(LoggerInterface::class, $protokoll);
		$a = $this->dienst(Antworter::class);
		$antwort = self::json($a->antworten(static fn () => throw new \RuntimeException('hunter2')), 409);
		self::assertSame('intern', $antwort['fehler']);
		self::assertStringNotContainsString('hunter2', json_encode($antwort, JSON_THROW_ON_ERROR));
		$ziel = self::json($a->antworten(static fn () => throw new ZielFehler(ZielFehler::RECHTE, 'Access denied')), 409);
		self::assertSame([ZielFehler::RECHTE, 'Access denied'], [$ziel['fehler'], $ziel['server']]);
		$ganz = self::json($a->antworten(static fn () => throw new GanzFehler(GanzFehler::SERVER_AELTER, '35.0.1')), 409);
		self::assertStringContainsString('35.0.1', $ganz['text']);
		self::assertStringContainsString('too short', self::json($a->antworten(static fn () => throw new \InvalidArgumentException('passwort_zu_kurz')), 400)['text']);
	}

}
