<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Nexthosting;

use OCA\Komplettsicherung\Nexthosting\NexthostingFehler;

/** Fehlerantworten, kaputte und zu große Antworten, Zeitgrenzen. Geprüft über erneuern, das jeden Fehler durchreicht. */
class ClientTest extends NexthostingTestfall {
	protected function setUp(): void {
		parent::setUp();
		$this->verbunden();
	}

	/**
	 * @dataProvider antworten
	 * @param array{0: int, 1?: string, 2?: array<string, string>} $antwort
	 */
	public function testFehler(array $antwort, string $code, ?int $warten): void {
		$this->antworten[] = $antwort;
		$e = $this->nhFehler($code, fn () => $this->verwaltung->erneuern());
		self::assertSame($warten, $e->warten());
		self::assertNull($e->getPrevious());
	}

	public static function antworten(): array {
		$codes = [[503, 'ausgeschaltet', 300], [429, 'zu_oft', 600], [422, 'rueckadresse', null], [422, 'eingabe', null], [404, 'kopplung_unbekannt', null], [400, 'code_ungueltig', null], [410, 'code_abgelaufen', null],
			[409, 'code_benutzt', null], [400, 'pruefwert_falsch', null], [409, 'kein_speicher', null], [409, 'gesperrt', null], [409, 'zu_viele_bereiche', null], [409, 'bereich_unbekannt', null],
			[503, 'speicher_nicht_erreichbar', 30], [502, 'speicher_fehler', null], [401, 'token_ungueltig', null], [410, 'getrennt', null], [500, 'intern', 300]];
		$aus = [];
		foreach ($codes as [$status, $code, $warten]) {
			$aus[$code] = [self::fehler($status, $code), $code, $warten];
		}
		return $aus + [
			'unbekannter Code' => [self::fehler(409, 'etwas_neues'), 'intern', 300],
			'429 mit Retry-After' => [self::fehler(429, 'zu_oft', '120'), 'zu_oft', 120],
			'429 ohne JSON' => [[429, '<html>Too Many Requests</html>', ['Retry-After' => '45']], 'zu_oft', 45],
			'Retry-After unsinnig groß' => [self::fehler(503, 'speicher_nicht_erreichbar', '99999999'), 'speicher_nicht_erreichbar', 86400],
			'Retry-After kaputt' => [self::fehler(503, 'speicher_nicht_erreichbar', 'bald'), 'speicher_nicht_erreichbar', 30],
			'503 ohne JSON' => [[503, 'Wartung'], 'intern', 300],
			'401 von einem Proxy' => [[401, '<html>'], 'intern', 300],
			'token_ungueltig mit falschem Status' => [self::fehler(500, 'token_ungueltig'), 'intern', 300],
			'Umleitung' => [[302, '', ['Location' => 'https://evil.example/']], 'intern', 300],
			'kaputtes JSON' => [[200, '{"ok":true,'], 'intern', 300],
			'JSON ohne ok' => [[200, '{"token":"x"}'], 'intern', 300],
			'JSON ist kein Objekt' => [[200, '"ok"'], 'intern', 300],
			'leer' => [[200, ''], 'intern', 300],
			'zu groß' => [[200, '{"ok":true,"x":"' . str_repeat('a', 40000) . '"}'], 'intern', 300],
		];
	}

	public function testAbbruchWegenGroesseUndNetzfehler(): void {
		$this->antworten[] = new \RuntimeException('cURL error 42: Callback aborted (see …) for https://nexthosting.net');
		self::assertSame('antwort_zu_gross', $this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verwaltung->erneuern())->technik());
		$this->antworten[] = new \RuntimeException('cURL error 28: Operation timed out; Authorization: Bearer ' . self::TOKEN);
		$e = $this->nhFehler(NexthostingFehler::NICHT_ERREICHBAR, fn () => $this->verwaltung->erneuern());
		self::assertSame(['curl_28', null], [$e->technik(), $e->getPrevious()]);
	}

	public function testGrenzeFuerDieAntwortImLaufendenEmpfang(): void {
		$this->antworten[] = self::fehler(500, 'intern');
		$this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verwaltung->erneuern());
		$abbruch = $this->anfragen[0]['optionen']['curl'][CURLOPT_PROGRESSFUNCTION];
		self::assertSame([0, 1], [$abbruch(null, 0, 32768, 0, 0), $abbruch(null, 0, 32769, 0, 0)]);
	}

	public function testBasisadresseNurAusConfigPhp(): void {
		$this->basisadresse = 'http://127.0.0.1:8198';
		$this->antworten[] = self::fehler(500, 'intern');
		$this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verwaltung->erneuern());
		self::assertSame('http://127.0.0.1:8198/nextcloud-sicherung/erneuern', $this->anfragen[0]['url']);
		self::assertSame(['allow_local_address' => true], $this->anfragen[0]['optionen']['nextcloud']);
		foreach (['http://x/pfad', 'ftp://x', 'https://u:p@x', ' https://x', 'x'] as $falsch) {
			$this->basisadresse = $falsch;
			$this->antworten[] = self::fehler(500, 'intern');
			$this->nhFehler(NexthostingFehler::INTERN, fn () => $this->verwaltung->erneuern());
			self::assertStringStartsWith('https://nexthosting.net/', end($this->anfragen)['url']);
		}
	}
}
