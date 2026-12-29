<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\HttpVerbindung;
use OCA\Komplettsicherung\Ziel\S3Ziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\Http\Client\LocalServerException;
use PHPUnit\Framework\Attributes\DataProvider;

class S3ZielTest extends ZielTestfall {
	private const GEHEIM = 'geheimer/Schluessel+1234567890';

	/** @param list<array{0: int, 1?: string, 2?: array<string, string>}|\Throwable> $antworten */
	private function ziel(array $antworten, bool $pfadstil = true, string $endpunkt = 'https://s3.example.com', string $ordner = 'sicherung'): S3Ziel {
		$http = new HttpVerbindung($this->http($antworten), $this->adresse(), $this->l(), false);
		return new S3Ziel($http, $this->l(), $endpunkt, 'eu-1', 'eimer', $ordner, 'KENNUNG', self::GEHEIM, $pfadstil);
	}

	private static function fehlerXml(string $code, string $text): string {
		return '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . $code . '</Code><Message>' . $text . '</Message><RequestId>1</RequestId></Error>';
	}

	public function testSchreibenSchicktSignierteAnfrageOhneUmleitungen(): void {
		$this->ziel([[200]])->schreiben('packs/ab/cd', 'inhalt');
		$a = $this->anfragen[0];
		self::assertSame(['PUT', 'https://s3.example.com/eimer/sicherung/packs/ab/cd'], [$a['methode'], $a['url']]);
		self::assertSame('inhalt', $a['optionen']['body']);
		self::assertFalse($a['optionen']['allow_redirects']);
		self::assertFalse($a['optionen']['nextcloud']['allow_local_address']);
		self::assertSame(hash('sha256', 'inhalt'), $a['optionen']['headers']['x-amz-content-sha256']);
		self::assertStringNotContainsString(self::GEHEIM, print_r($a, true));
	}

	public function testHostStilUndPort(): void {
		$this->ziel([[204]], false, 'https://s3.example.com:9000')->loeschen('a');
		self::assertSame('https://eimer.s3.example.com:9000/sicherung/a', $this->anfragen[0]['url']);
	}

	public function testListeMitFortsetzung(): void {
		$seite = static fn (string $inhalt, string $weiter): string => '<?xml version="1.0"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><EncodingType>url</EncodingType><IsTruncated>'
			. ($weiter === '' ? 'false' : 'true') . '</IsTruncated>' . ($weiter === '' ? '' : '<NextContinuationToken>' . $weiter . '</NextContinuationToken>') . $inhalt . '</ListBucketResult>';
		$datei = static fn (string $name, int $groesse): string => '<Contents><Key>' . $name . '</Key><Size>' . $groesse . '</Size></Contents>';
		$ziel = $this->ziel([
			[200, $seite($datei('sicherung/packs/a', 1) . $datei('sicherung/packs/fremd%20e', 9), 'x+/=1')],
			[200, $seite($datei('sicherung%2Fpacks%2Fb', 2) . $datei('sicherung/packs/c.0123abcd.teil', 3), '')],
		]);
		self::assertSame(['packs/a' => 1, 'packs/b' => 2], iterator_to_array($ziel->auflisten('packs/')));
		self::assertStringContainsString('prefix=sicherung%2Fpacks%2F', $this->anfragen[0]['url']);
		self::assertStringContainsString('continuation-token=x%2B%2F%3D1', $this->anfragen[1]['url']);
	}

	/** Leere Seiten mit immer neuer Fortsetzung hielten den Lauf sonst für immer fest. */
	public function testLeereSeitenOhneEnde(): void {
		$seiten = [];
		for ($i = 0; $i < 200; $i++) {
			$seiten[] = [200, '<ListBucketResult><IsTruncated>true</IsTruncated><NextContinuationToken>' . $i . '</NextContinuationToken></ListBucketResult>'];
		}
		$ziel = $this->ziel($seiten);
		$this->erwarte(ZielFehler::SERVER, static fn () => iterator_to_array($ziel->auflisten('')));
		self::assertCount(101, $this->anfragen);
	}

	public function testAbgeschnitteneListeOhneFortsetzungIstEinFehler(): void {
		$ziel = $this->ziel([[200, '<ListBucketResult><IsTruncated>true</IsTruncated></ListBucketResult>']]);
		$this->erwarte(ZielFehler::SERVER, static fn () => iterator_to_array($ziel->auflisten('')));
	}

	/** Nach dem Vertragsende lehnt unser Speicher alles ab. „Gibt es nicht“ wäre für die Prüfung ein Schaden an den Sicherungen. */
	public function testGesperrterSpeicherIstKeinSchaden(): void {
		$nein = [403, '<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Dieser Speicher ist nicht verfügbar.</Message></Error>'];
		$ziel = $this->ziel([[403, ''], $nein, $nein, $nein]);
		// HEAD nennt keinen Grund, deshalb fragt das Ziel mit GET nach
		$this->erwarte(ZielFehler::GESPERRT, static fn () => $ziel->groesse('packs/a'));
		$this->erwarte(ZielFehler::GESPERRT, static fn () => iterator_to_array($ziel->auflisten('')));
		$this->erwarte(ZielFehler::GESPERRT, static fn () => $ziel->lesen('packs/a'));
	}

	/** @return array<string, array{int, string, string, string}> Status, S3-Code, Meldung, unser Code */
	public static function fehlerliste(): array {
		return [
			'Nexthosting Paket voll' => [403, 'QuotaExceeded', 'Speicher voll – Paket erweitern.', ZielFehler::VOLL],
			'Nexthosting Ausgabenlimit' => [403, 'QuotaExceeded', 'Ausgabenlimit erreicht – Limit im Panel erhöhen.', ZielFehler::VOLL],
			'Nexthosting Zahlung offen' => [403, 'AccessDenied', 'Zahlung offen – der Speicher ist gesperrt. Bitte im Kundenbereich prüfen.', ZielFehler::GESPERRT],
			'Nexthosting beendet' => [403, 'AccessDenied', 'Dieser Speicher ist nicht verfügbar.', ZielFehler::GESPERRT],
			'Nexthosting keine Rechte' => [403, 'AccessDenied', 'Zugriff verweigert.', ZielFehler::RECHTE],
			'507' => [507, '', '', ZielFehler::VOLL],
			'Ceph voll' => [403, 'QuotaExceeded', '', ZielFehler::VOLL],
			'Garage voll' => [403, 'AccessDenied', 'Forbidden: Bucket size quota is reached, cannot upload', ZielFehler::VOLL],
			'Garage falscher Schlüssel' => [403, 'AccessDenied', 'Forbidden: Invalid signature', ZielFehler::ANMELDUNG],
			'Schlüssel unbekannt' => [403, 'InvalidAccessKeyId', '', ZielFehler::ANMELDUNG],
			'Schlüssel falsch' => [403, 'SignatureDoesNotMatch', '', ZielFehler::ANMELDUNG],
			'Bucket fehlt' => [404, 'NoSuchBucket', '', ZielFehler::EINSTELLUNG],
			'Datei fehlt' => [404, 'NoSuchKey', '', ZielFehler::FEHLT],
			'gedrosselt' => [503, 'SlowDown', '', ZielFehler::DROSSELUNG],
			'kaputt' => [500, 'InternalError', '', ZielFehler::SERVER],
		];
	}

	#[DataProvider('fehlerliste')]
	public function testFehlerWerdenEinheitlich(int $status, string $s3, string $meldung, string $erwartet): void {
		$ziel = $this->ziel([[$status, $s3 === '' ? '' : self::fehlerXml($s3, $meldung)]]);
		$e = $this->erwarte($erwartet, static fn () => $ziel->schreiben('a', 'x'));
		if ($meldung !== '') {
			self::assertStringContainsString($meldung, $e->serverText());
		}
	}

	public function testHeadFragtBeiFehlerNachDemGrund(): void {
		$ziel = $this->ziel([[403], [403, self::fehlerXml('SignatureDoesNotMatch', 'x')]]);
		$this->erwarte(ZielFehler::ANMELDUNG, static fn () => $ziel->groesse('a'));
	}

	public function testGroesse(): void {
		$ziel = $this->ziel([[200, '', ['Content-Length' => '17']], [404]]);
		self::assertSame(17, $ziel->groesse('a'));
		self::assertNull($ziel->groesse('a'));

		// Apache nennt bei leeren Dateien keine Länge
		$ziel = $this->ziel([[200], [416, '', ['Content-Range' => 'bytes */0']], [200], [200, ''], [200], [206, 'x', ['Content-Range' => 'bytes 0-0/99']], [200], [206, 'x']]);
		self::assertSame([0, 0, 99], [$ziel->groesse('a'), $ziel->groesse('a'), $ziel->groesse('a')]);
		$this->erwarte(ZielFehler::SERVER, static fn () => $ziel->groesse('a'));
	}

	public function testTeilLesenAuchOhneRangeUndZuKurz(): void {
		$ziel = $this->ziel([[206, 'cde'], [200, 'abcdefgh'], [206, 'c']]);
		self::assertSame('cde', $ziel->lesenTeil('a', 2, 3));
		self::assertSame('bytes=2-4', $this->anfragen[0]['optionen']['headers']['range']);
		self::assertSame('cde', $ziel->lesenTeil('a', 2, 3));
		$this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->lesenTeil('a', 2, 3));
	}

	public function testTeilMitAndererSpanneAlsVerlangt(): void {
		// Nextcloud antwortet auf „bytes=0-0“ mit der ganzen Datei
		$ziel = $this->ziel([[206, 'abcdef', ['Content-Range' => 'bytes 0-5/6']], [206, 'abc', ['Content-Range' => 'bytes 0-2/6']]]);
		self::assertSame('a', $ziel->lesenTeil('a', 0, 1));
		$this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->lesenTeil('a', 2, 3));
	}

	public function testUmleitungNenntNurDenRechner(): void {
		$ziel = $this->ziel([[301, '', ['Location' => 'https://anders.example.org/x?X-Amz-Signature=abc']]]);
		$e = $this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $ziel->lesen('a'));
		self::assertStringContainsString('anders.example.org', $e->serverText());
		self::assertStringNotContainsString('Signature', $e->serverText());
		self::assertCount(1, $this->anfragen);
	}

	public function testNetzfehlerOhneFremdeAusnahme(): void {
		$ziel = $this->ziel([new \RuntimeException('cURL error 60: SSL certificate problem: certificate has expired (see https://curl.haxx.se) for https://s3.example.com/')]);
		$e = $this->erwarte(ZielFehler::VERBINDUNG, static fn () => $ziel->lesen('a'));
		self::assertStringContainsString('has expired', $e->serverText());
		self::assertNull($e->getPrevious());
	}

	public function testEigenesNetzNurMitSchalter(): void {
		$ziel = $this->ziel([], endpunkt: 'https://nas.lan');
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $ziel->lesen('a'));
		self::assertSame([], $this->anfragen);
		$ziel = $this->ziel([new LocalServerException('x')]);
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $ziel->lesen('a'));
	}

	public function testUngueltigeNamenGehenNieHinaus(): void {
		$ziel = $this->ziel([]);
		foreach (['', '../x', 'a//b', 'a b', '/a', 'a.teil', "a\n"] as $name) {
			$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $ziel->loeschen($name));
		}
	}

	/** So antwortet „rclone serve s3“ */
	public function testAusschnittMitStatus200(): void {
		$ziel = $this->ziel([[200, 'cde', ['Content-Range' => 'bytes 2-4/8']]]);
		self::assertSame('cde', $ziel->lesenTeil('a', 2, 3));
	}
}
