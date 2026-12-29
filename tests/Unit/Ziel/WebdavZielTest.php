<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\HttpVerbindung;
use OCA\Komplettsicherung\Ziel\WebdavZiel;
use OCA\Komplettsicherung\Ziel\ZielFehler;

class WebdavZielTest extends ZielTestfall {
	private const WURZEL = 'https://cloud.example.com/remote.php/dav/files/anna';

	/** @param list<array{0: int, 1?: string, 2?: array<string, string>}|\Throwable> $antworten */
	private function ziel(array $antworten, string $ordner = 'Meine Sicherung'): WebdavZiel {
		return new WebdavZiel(new HttpVerbindung($this->http($antworten), $this->adresse(), $this->l(), false), $this->l(), self::WURZEL, 'anna', 'pass-wort', $ordner);
	}

	private static function eintrag(string $pfad, ?int $groesse, string $zeit = 'Wed, 01 Jan 2020 00:00:00 GMT'): string {
		return '<d:response><d:href>/remote.php/dav/files/anna/' . $pfad . '</d:href><d:propstat><d:prop><d:getlastmodified>' . $zeit . '</d:getlastmodified>'
			. ($groesse === null ? '<d:resourcetype><d:collection/></d:resourcetype>' : '<d:resourcetype/><d:getcontentlength>' . $groesse . '</d:getcontentlength>')
			. '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
	}

	private static function liste(string ...$eintraege): string {
		return '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">' . implode('', $eintraege) . '</d:multistatus>';
	}

	public function testSchreibenGehtUeberZwischennamen(): void {
		$da = self::liste(self::eintrag('Meine%20Sicherung/', null));
		$this->ziel([[207, $da], [201], [201]])->schreiben('config', 'inhalt');
		[, $put, $move] = $this->anfragen;
		self::assertSame('PUT', $put['methode']);
		self::assertMatchesRegularExpression('~/anna/Meine%20Sicherung/config\.[0-9a-f]{8}\.teil$~', $put['url']);
		self::assertSame(['MOVE', $put['url']], [$move['methode'], $move['url']]);
		self::assertSame(self::WURZEL . '/Meine%20Sicherung/config', $move['optionen']['headers']['Destination']);
		self::assertSame('T', $move['optionen']['headers']['Overwrite']);
	}

	public function testAbbruchRaeumtDenRestWegUndNenntDenErstenFehler(): void {
		$da = self::liste(self::eintrag('Meine%20Sicherung/', null));
		$ziel = $this->ziel([[207, $da], [507, '<d:error xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns"><s:message>Insufficient space in x</s:message></d:error>'], [404]]);
		$e = $this->erwarte(ZielFehler::VOLL, static fn () => $ziel->schreiben('config', 'inhalt'));
		self::assertStringContainsString('Insufficient space', $e->serverText());
		self::assertSame('DELETE', $this->anfragen[2]['methode']);
		self::assertStringEndsWith('.teil', $this->anfragen[2]['url']);
	}

	public function testFehlendeOrdnerWerdenEinzelnAngelegt(): void {
		$this->ziel([[404], [404], [201], [201], [201], [201]])->schreiben('packs/ab', 'x');
		self::assertSame(['PROPFIND', 'PROPFIND', 'MKCOL', 'MKCOL', 'PUT', 'MOVE'], array_column($this->anfragen, 'methode'));
		self::assertStringEndsWith('/Meine%20Sicherung/packs/', $this->anfragen[3]['url']);
	}

	public function testAuflistenLiestUnterordnerUndLaesstResteUndFremdesWeg(): void {
		$ziel = $this->ziel([
			[207, self::liste(self::eintrag('Meine%20Sicherung/', null), self::eintrag('Meine%20Sicherung/config', 5), self::eintrag('Meine%20Sicherung/packs/', null), self::eintrag('Meine%20Sicherung/Urlaub%202026.jpg', 7))],
			[207, self::liste(self::eintrag('Meine%20Sicherung/packs/', null), self::eintrag('Meine%20Sicherung/packs/ab', 6), self::eintrag('Meine%20Sicherung/packs/cd.0123abcd.teil', 7))],
		]);
		self::assertSame(['config' => 5, 'packs/ab' => 6], iterator_to_array($ziel->auflisten('')));
	}

	public function testResteLoeschenNurAlte(): void {
		$ziel = $this->ziel([
			[207, self::liste(self::eintrag('Meine%20Sicherung/a.00000000.teil', 5), self::eintrag('Meine%20Sicherung/b.00000000.teil', 5, gmdate('D, d M Y H:i:s') . ' GMT'), self::eintrag('Meine%20Sicherung/c', 1))],
			[204],
		]);
		self::assertSame(1, $ziel->resteLoeschen());
		self::assertStringEndsWith('/a.00000000.teil', $this->anfragen[1]['url']);
		self::assertSame('true', $this->anfragen[1]['optionen']['headers']['X-NC-Skip-Trashbin']);
	}

	public function testAbgebrocheneListeIstEinFehler(): void {
		$ziel = $this->ziel([[207, substr(self::liste(self::eintrag('Meine%20Sicherung/config', 5)), 0, -10)]]);
		$this->erwarte(ZielFehler::SERVER, static fn () => iterator_to_array($ziel->auflisten('')));
	}

	public function testDokumenttypWirdNichtGelesen(): void {
		$ziel = $this->ziel([[207, '<!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]>' . self::liste()]]);
		$this->erwarte(ZielFehler::SERVER, static fn () => iterator_to_array($ziel->auflisten('')));
	}

	public function testFehlercodesOhnePasswortImText(): void {
		foreach ([401 => ZielFehler::ANMELDUNG, 403 => ZielFehler::RECHTE, 404 => ZielFehler::FEHLT, 413 => ZielFehler::EINSTELLUNG, 423 => ZielFehler::SERVER, 429 => ZielFehler::DROSSELUNG, 507 => ZielFehler::VOLL] as $status => $code) {
			$ziel = $this->ziel([[$status, '<x xmlns:s="s"><s:message>falsch: pass-wort ' . base64_encode('pass-wort') . '</s:message></x>']]);
			$e = $this->erwarte($code, static fn () => $ziel->lesen('a'));
			self::assertStringNotContainsString('pass-wort', $e->serverText());
			self::assertStringNotContainsString(base64_encode('pass-wort'), $e->serverText());
		}
	}

	public function testPlatz(): void {
		$antwort = static fn (string $frei): string => self::liste('<d:response><d:href>/x</d:href><d:propstat><d:prop><d:quota-used-bytes>10</d:quota-used-bytes><d:quota-available-bytes>' . $frei . '</d:quota-available-bytes></d:prop></d:propstat></d:response>');
		$ziel = $this->ziel([[207, $antwort('90')], [207, $antwort('-3')], [404]]);
		self::assertSame(['belegt' => 10, 'gesamt' => 100], $ziel->platz());
		self::assertSame(['belegt' => 10, 'gesamt' => null], $ziel->platz());
		self::assertSame(['belegt' => null, 'gesamt' => null], $ziel->platz());
	}
}
