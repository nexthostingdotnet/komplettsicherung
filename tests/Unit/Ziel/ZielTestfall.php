<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\Serveradresse;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/** Gemeinsame Attrappen: Übersetzung und ein HTTP-Dienst, der Anfragen merkt und vorbereitete Antworten liefert. */
abstract class ZielTestfall extends TestCase {
	/** @var list<array{methode: string, url: string, optionen: array<string, mixed>}> */
	protected array $anfragen = [];

	protected function l(): IL10N {
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, $werte = []): string => $werte === [] ? $text : vsprintf($text, (array)$werte));
		// Wie Nextcloud: Eine Zahl gilt in der Zeitzone von PHP, dort immer UTC, ein DateTime in seiner eigenen
		$l->method('l')->willReturnCallback(static fn (string $art, \DateTime|int $wert): string => is_int($wert) ? gmdate('Y-m-d', $wert) : $wert->format('Y-m-d'));
		return $l;
	}

	/** Auflöser ohne Netz: alles liegt auf einer öffentlichen Adresse, „nas.lan“ im eigenen Netz. */
	protected function adresse(): Serveradresse {
		return new Serveradresse($this->l(), static fn (string $host): array => $host === 'nas.lan' ? ['192.168.1.5'] : ['93.184.215.14']);
	}

	/** @param list<array{0: int, 1?: string, 2?: array<string, string>}|\Throwable> $antworten Status, Inhalt, Kopfzeilen */
	protected function http(array $antworten): IClientService {
		$client = $this->createStub(IClient::class);
		$client->method('request')->willReturnCallback(function (string $methode, string $url, array $optionen) use (&$antworten): IResponse {
			$this->anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen];
			$a = array_shift($antworten);
			self::assertNotNull($a, 'unerwartete Anfrage: ' . $methode . ' ' . $url);
			if ($a instanceof \Throwable) {
				throw $a;
			}
			$antwort = $this->createStub(IResponse::class);
			$antwort->method('getStatusCode')->willReturn($a[0]);
			$antwort->method('getBody')->willReturn($a[1] ?? '');
			$antwort->method('getHeader')->willReturnCallback(static fn (string $name): string => $a[2][$name] ?? '');
			return $antwort;
		});
		$dienst = $this->createStub(IClientService::class);
		$dienst->method('newClient')->willReturn($client);
		return $dienst;
	}

	/** Fehler samt Code prüfen und zurückgeben. */
	protected function erwarte(string $code, callable $tun): ZielFehler {
		try {
			$tun();
		} catch (ZielFehler $e) {
			self::assertSame($code, $e->getMessage(), $e->serverText());
			return $e;
		}
		self::fail('kein ZielFehler, erwartet: ' . $code);
	}
}
