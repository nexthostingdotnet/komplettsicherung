<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\Serveradresse;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use PHPUnit\Framework\Attributes\DataProvider;

class ServeradresseTest extends ZielTestfall {
	/** @return list<array{string}> */
	public static function privateAdressen(): array {
		return array_map(static fn (string $ip): array => [$ip], ['10.1.2.3', '127.0.0.1', '172.31.0.1', '192.168.1.5', '100.64.0.1', '::1', 'fd12::1', '::ffff:10.0.0.1', '64:ff9b::c0a8:105', '2002:c0a8:105::1', '[::1]']);
	}

	#[DataProvider('privateAdressen')]
	public function testPrivateNurMitSchalter(string $ip): void {
		$this->erwarte(ZielFehler::EINSTELLUNG, fn () => $this->adresse()->pruefen($ip, false));
		self::assertSame(trim($ip, '[]'), $this->adresse()->pruefen($ip, true));
	}

	/** @return list<array{string}> */
	public static function immerGesperrt(): array {
		return array_map(static fn (string $ip): array => [$ip], ['169.254.169.254', '0.0.0.0', '224.0.0.1', '255.255.255.255', 'fe80::1', 'ff02::1', '::ffff:169.254.169.254', '::']);
	}

	#[DataProvider('immerGesperrt')]
	public function testAuchMitSchalterGesperrt(string $ip): void {
		$this->erwarte(ZielFehler::EINSTELLUNG, fn () => $this->adresse()->pruefen($ip, true));
	}

	public function testEinePrivateAdresseReichtZumAblehnen(): void {
		$adresse = new Serveradresse($this->l(), static fn (): array => ['93.184.215.14', '10.0.0.1']);
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $adresse->pruefen('zwei.example.com', false));
	}

	public function testNamen(): void {
		self::assertSame('93.184.215.14', $this->adresse()->pruefen('S3.Example.com', false));
		foreach (['', 'a b', 'a/b', 'nutzer@host', "a\nb", 'a:21', '-x', 'a..'] as $name) {
			self::assertFalse(Serveradresse::hostGueltig($name), $name);
		}
		$leer = new Serveradresse($this->l(), static fn (): array => []);
		$this->erwarte(ZielFehler::VERBINDUNG, static fn () => $leer->pruefen('fehlt.example.com', false));
		self::assertSame('[::1]', Serveradresse::fuerUrl('::1'));
		$echt = new Serveradresse($this->l());
		self::assertSame(['127.0.0.1', '::1'], $echt->alle('eimer.localhost', true));
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $echt->alle('eimer.localhost', false));
	}
}
