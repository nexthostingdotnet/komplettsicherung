<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;

class VerwaltungTest extends NexthostingTestfall {
	protected function setUp(): void {
		parent::setUp();
		$this->verbunden();
	}

	public function testErneuernTauschtDenSchluessel(): void {
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2', 'secret_key' => 'neues-geheimnis']);
		$this->verwaltung->erneuern();
		self::assertSame(['SCHLUESSEL2', 'neues-geheimnis'], [$this->gespeichert[0]['schluessel_id'], $this->gespeichert[0]['geheimer_schluessel']]);
		self::assertSame(['erneuern'], $this->wege());
		self::assertSame('', $this->anfragen[0]['optionen']['body']);
		self::assertSame('erneuert', $this->uebersicht->daten()['ergebnis']['code']);
		self::assertTrue($this->uebersicht->daten()['verbindung']['ziel_aktiv']);
		self::assertSame(self::TOKEN, $this->merker->token($this->merker->verbindung()));
	}

	public function testErneuernTraegtEinAuchWennDieProbeScheitert(): void {
		$this->probeGut = false;
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2']);
		$this->verwaltung->erneuern();
		self::assertSame('SCHLUESSEL2', $this->ziel['werte']['schluessel_id'], 'der alte Schlüssel gilt nicht mehr');
		self::assertSame('fehler', $this->uebersicht->daten()['ergebnis']['schritte'][0]['ergebnis']);
	}

	public function testErneuernErsetztKeinAnderesZiel(): void {
		$this->ziel = ['art' => 'webdav', 'werte' => ['adresse' => 'https://dav.example'], 'gesetzt' => [], 'fingerabdruck' => '', 'hinweise' => []];
		$this->antworten[] = self::abholenGut(['access_key' => 'SCHLUESSEL2']);
		$this->verwaltung->erneuern();
		self::assertSame('webdav', $this->ziel['art']);
		self::assertSame('wartet', $this->uebersicht->daten()['zustand']);
	}

	public function testErneuernOhneZielRichtetEsWiederEin(): void {
		$this->ziel = null;
		$this->antworten[] = self::abholenGut();
		$this->verwaltung->erneuern();
		self::assertSame('s3', $this->ziel['art']);
	}

	public function testErneuernFuerAnderenBereichWirdAbgelehnt(): void {
		$this->antworten[] = self::abholenGut(['bereich' => 'fremd-1']);
		$this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verwaltung->erneuern());
		self::assertSame('SCHLUESSEL1', $this->ziel['werte']['schluessel_id']);
	}

	public function testTrennen(): void {
		$this->antworten[] = [200, self::json(['ok' => true, 'getrennt' => true])];
		self::assertSame(['abgemeldet' => true, 'ziel_entfernt' => true, 'verbindungen' => null], $this->verwaltung->trennen());
		self::assertNull($this->ziel);
		self::assertSame(['aus', 'abgemeldet'], [$this->uebersicht->daten()['zustand'], $this->uebersicht->daten()['ergebnis']['code']]);
		self::assertStringContainsString('backups and your contract at Nexthosting are kept', $this->uebersicht->daten()['ergebnis']['text']);
		$this->nhFehler(NexthostingFehler::NICHT_VERBUNDEN, fn () => $this->verwaltung->trennen());
	}

	/** Der Vertrag ist schon beendet: Dann verspricht das Trennen nicht mehr, dass Sicherungen und Vertrag bleiben */
	public function testTrennenNachVertragsende(): void {
		$this->antworten[] = self::standGut([], ['status' => 'beendet', 'aufbewahrt_bis' => '2099-01-01T00:00:00Z'], null);
		$this->standabfrage->vonHand();
		$verbindung = $this->merker->verbindung();
		foreach (['abgemeldet_beendet' => [200, self::json(['ok' => true, 'getrennt' => true])], 'nur_hier_beendet' => new \RuntimeException('cURL error 7: Failed to connect')] as $code => $antwort) {
			$stand = $this->merker->stand();
			$this->antworten[] = $antwort;
			$this->verwaltung->trennen();
			$e = $this->uebersicht->daten()['ergebnis'];
			self::assertSame($code, $e['code']);
			self::assertStringNotContainsString('are kept', $e['text']);
			$this->merker->verbindungMerken($verbindung);
			$this->merker->standMerken($stand);
		}
	}

	public function testTrennenBeiAusfall(): void {
		$this->antworten[] = self::standGut();
		$this->standabfrage->vonHand();
		foreach ([new \RuntimeException('cURL error 7: Failed to connect')] as $ausfall) {
			$this->antworten[] = $ausfall;
			$e = $this->verwaltung->trennen();
			self::assertSame(['abgemeldet' => false, 'ziel_entfernt' => true, 'verbindungen' => 'https://nexthosting.net/account/nextcloud-verbindungen'], $e);
		}
		self::assertNull($this->merker->verbindung());
		self::assertNull($this->ziel);
		self::assertStringContainsString('backups and your contract at Nexthosting are kept', $this->uebersicht->daten()['ergebnis']['text']);
	}

	public function testWaehrendEinesLaufsBleibtAllesWieEsIst(): void {
		$ziel = $this->ziel;
		$this->laufOffen = true;
		$this->nhFehler(NexthostingFehler::BELEGT, fn () => $this->verwaltung->trennen());
		$this->nhFehler(NexthostingFehler::BELEGT, fn () => $this->verwaltung->erneuern());
		self::assertSame([[], $ziel], [$this->anfragen, $this->ziel], 'auch der alte Schlüssel gilt noch');
		self::assertNotNull($this->merker->verbindung());
	}

	/** „Speicher trennen“ vergisst alles hier und widerruft dann, was noch auf ein Ja wartete */
	public function testWartendenZugangWiderrufen(): void {
		foreach ([[200, self::json(['ok' => true])], self::fehler(500, 'intern')] as $i => $antwort) {
			// Ohne bestehende Verbindung fragt jeder neue Zugang nach
			$this->verwaltung->vergessen();
			$state = $this->starten();
			$this->antworten[] = self::abholenGut();
			$this->verbinden->zurueck($state, self::CODE, 'admin', self::BROWSER);
			$wartend = $this->verwaltung->wartend();
			self::assertNotNull($wartend);
			$this->verwaltung->vergessen();
			self::assertNull($this->verwaltung->wartend());
			$this->anfragen = [];
			$this->antworten[] = $antwort;
			$this->verwaltung->widerrufen($wartend);
			self::assertSame(['trennen'], $this->wege());
			self::assertSame($i === 0 ? null : 'nur_hier_getrennt', $this->merker->ergebnis()['code'] ?? null);
		}
	}

	public function testTrennenOhneLesbaresToken(): void {
		$this->entschluesselbar = false;
		self::assertFalse($this->verwaltung->trennen()['abgemeldet']);
		self::assertSame([], $this->anfragen);
		self::assertNull($this->merker->verbindung());
	}

	public function testTrennenLaesstEinAnderesZielStehen(): void {
		$this->ziel = ['art' => 'ordner', 'werte' => ['pfad' => '/mnt/x'], 'gesetzt' => [], 'fingerabdruck' => '', 'hinweise' => []];
		$this->antworten[] = self::fehler(401, 'token_ungueltig');
		self::assertSame(['abgemeldet' => true, 'ziel_entfernt' => false, 'verbindungen' => null], $this->verwaltung->trennen());
		self::assertSame('ordner', $this->ziel['art']);
	}

	public function testVergessenSendetNichts(): void {
		$this->verwaltung->vergessen();
		self::assertSame([], $this->anfragen);
		self::assertSame([], $this->einstellungen);
	}
}
