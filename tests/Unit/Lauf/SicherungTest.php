<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;

final class SicherungTest extends Kerntest {
	public function testErsteUndZweiteSicherung(): void {
		$this->einrichten();
		$gross = random_bytes(9 * 1024 * 1024 + 17);
		$this->datei('alice/files/gross.bin', $gross);
		$this->datei('alice/files/leer.txt', '');
		$this->datei("alice/files/\xffkein-utf8", 'x');
		$this->datei('alice/files/Ordner/Tief/text.txt', 'Hallo');
		$this->datei('bob/files/123', 'zahl');
		// Erst wenn die letzte Änderung eine Minute her ist, darf „unverändert“ gelten
		Wanduhr::$versatz = 70.0;
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertSame(0, $e['pruefung_fehler']);
		$i = $this->inhalt($e['stand']);
		self::assertSame($gross, $i['daten/alice/files/gross.bin']);
		self::assertSame('', $i['daten/alice/files/leer.txt']);
		self::assertSame('x', $i["daten/alice/files/\xffkein-utf8"]);
		self::assertSame('Hallo', $i['daten/alice/files/Ordner/Tief/text.txt']);
		self::assertSame('zahl', $i['daten/bob/files/123']);
		self::assertArrayHasKey('apps/0/spielapp/a.php', $i);
		self::assertArrayHasKey('themes/nh/thema.css', $i);

		$this->jetzt += 86400;
		$this->neuerProzess();
		$this->datei('bob/files/neu.txt', 'neu');
		$zwei = $this->sichere();
		self::assertSame(1, $zwei['zaehler']['gelesen']);
		self::assertSame($e['zaehler']['dateien'], $zwei['zaehler']['unveraendert']);
		self::assertLessThan(20000, $zwei['neu_bytes']);
		self::assertSame($gross, $this->inhalt($zwei['stand'])['daten/alice/files/gross.bin']);
		self::assertCount(2, $this->dienst(Staende::class)->liste());
	}
}
