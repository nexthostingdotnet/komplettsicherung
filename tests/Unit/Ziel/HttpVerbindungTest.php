<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\CurlFehler;
use OCA\Komplettsicherung\Ziel\HttpVerbindung;
use OCA\Komplettsicherung\Ziel\Serveradresse;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\Http\Client\LocalServerException;

final class HttpVerbindungTest extends ZielTestfall {
	/** @return array<int, mixed> */
	private function curl(int $nr = 0): array {
		$c = $this->anfragen[$nr]['optionen']['curl'];
		self::assertIsArray($c);
		return $c;
	}

	/** Der Name wird genau einmal aufgelöst; curl verbindet mit dem, was geprüft wurde. */
	public function testGeprueftesZielWirdFestgehalten(): void {
		$antworten = [['93.184.215.14', '2606:2800::1'], ['10.0.0.1']];
		$zahl = 0;
		$adresse = new Serveradresse($this->l(), static function () use (&$antworten, &$zahl): array {
			$zahl++;
			return array_shift($antworten) ?? [];
		});
		$v = new HttpVerbindung($this->http([[200], [200], [200]]), $adresse, $this->l(), false);
		$v->senden('GET', 'https://s3.example.com/a', []);
		$v->senden('GET', 'https://s3.example.com:8443/b', []);
		self::assertSame(1, $zahl);
		self::assertSame(['s3.example.com:443:93.184.215.14,[2606:2800::1]'], $this->curl(0)[CURLOPT_RESOLVE]);
		self::assertSame(['s3.example.com:8443:93.184.215.14,[2606:2800::1]'], $this->curl(1)[CURLOPT_RESOLVE]);
		$v->senden('GET', 'http://93.184.215.14/', []);
		self::assertArrayNotHasKey(CURLOPT_RESOLVE, $this->curl(2));
	}

	public function testNachVerbindungsfehlerNeuPruefen(): void {
		$antworten = [['93.184.215.14'], ['10.0.0.1']];
		$adresse = new Serveradresse($this->l(), static function () use (&$antworten): array {
			return array_shift($antworten) ?? [];
		});
		$v = new HttpVerbindung($this->http([new \RuntimeException('cURL error 7: Failed to connect (see https://curl)')]), $adresse, $this->l(), false);
		$this->erwarte(ZielFehler::VERBINDUNG, static fn () => $v->senden('GET', 'https://s3.example.com/a', []));
		// Jetzt zeigt der Name ins eigene Netz
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $v->senden('GET', 'https://s3.example.com/a', []));
		self::assertCount(1, $this->anfragen);
	}

	/** Ein Proxy darf Namen auflösen, die dieser Server nicht kennt. curl selbst darf es dann nicht nachholen. */
	public function testNichtAufloesbar(): void {
		$leer = new Serveradresse($this->l(), static fn (): array => []);
		$v = new HttpVerbindung($this->http([[200], new \RuntimeException('cURL error 7: Failed to connect'), new LocalServerException('No DNS record')]), $leer, $this->l(), false);
		self::assertSame(200, $v->senden('GET', 'https://nur-im-proxy.example/a', [])->status);
		self::assertSame(['nur-im-proxy.example:443:255.255.255.255'], $this->curl()[CURLOPT_RESOLVE]);
		for ($i = 0; $i < 2; $i++) {
			self::assertSame('The server name could not be resolved.', $this->erwarte(ZielFehler::VERBINDUNG, static fn () => $v->senden('GET', 'https://nur-im-proxy.example/a', []))->serverText());
		}
	}

	public function testSchreibweisen(): void {
		$v = new HttpVerbindung($this->http([[200], [200]]), $this->adresse(), $this->l(), false);
		$v->senden('GET', 'https://büro.example/a', []);
		self::assertSame(['büro.example:443:93.184.215.14', 'xn--bro-hoa.example:443:93.184.215.14'], $this->curl()[CURLOPT_RESOLVE]);
		$v->senden('GET', 'https://s3.example.com./a', []);
		self::assertSame(['s3.example.com.:443:93.184.215.14', 's3.example.com:443:93.184.215.14'], $this->curl(1)[CURLOPT_RESOLVE]);
	}

	public function testZuGrosseAntwortWirdAbgebrochen(): void {
		$v = new HttpVerbindung($this->http([[200], new \RuntimeException('cURL error 42: Callback aborted (see https://curl)')]), $this->adresse(), $this->l(), false);
		$v->senden('GET', 'https://s3.example.com/a', []);
		$c = $this->curl();
		self::assertFalse($c[CURLOPT_NOPROGRESS]);
		$weiter = $c[CURLOPT_PROGRESSFUNCTION];
		self::assertInstanceOf(\Closure::class, $weiter);
		self::assertSame([0, 1], [$weiter(null, 0, CurlFehler::MAX_LESEN, 0, 0), $weiter(null, 0, CurlFehler::MAX_LESEN + 1, 0, 0)]);
		$this->erwarte(ZielFehler::SERVER, static fn () => $v->senden('GET', 'https://s3.example.com/a', []));
	}
}
