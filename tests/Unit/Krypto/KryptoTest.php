<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Krypto;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\Kopf;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Krypto\Blockkrypto;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCA\Komplettsicherung\Krypto\Kompression;
use OCA\Komplettsicherung\Krypto\Notfallschluessel;
use OCA\Komplettsicherung\Krypto\Schluesselfach;
use OCA\Komplettsicherung\Krypto\Umschlag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KryptoTest extends TestCase {
	private static function scheitert(string $code, \Closure $tun): void {
		try {
			$tun();
		} catch (AblageFehler $e) {
			self::assertSame($code, $e->getMessage());
			return;
		}
		self::fail('kein Fehler');
	}

	public function testBlockHinUndZurueck(): void {
		$k = new Blockkrypto(Hauptschluessel::erzeugen());
		foreach (['', 'x', str_repeat('a', 100000), random_bytes(BlockSenke::HOECHSTENS)] as $klar) {
			$id = $k->id('d', $klar);
			$zu = $k->verschluesseln('d', $id, $klar);
			self::assertNotSame($zu, $k->verschluesseln('d', $id, $klar));
			self::assertSame($klar, $k->entschluesseln('d', $id, $zu));
		}
		self::assertLessThan(2000, strlen($k->verschluesseln('d', $k->id('d', str_repeat('a', 100000)), str_repeat('a', 100000))));
	}

	public function testBlockErkenntJedeAenderung(): void {
		$k = new Blockkrypto(Hauptschluessel::erzeugen());
		$id = $k->id('d', 'Inhalt');
		$zu = $k->verschluesseln('d', $id, 'Inhalt');
		for ($i = 0; $i < strlen($zu); $i++) {
			$falsch = $zu;
			$falsch[$i] = chr(ord($falsch[$i]) ^ 1);
			self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $k->entschluesseln('d', $id, $falsch));
		}
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $k->entschluesseln('b', $id, $zu));
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $k->entschluesseln('d', $k->id('d', 'anderer'), $zu));
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $k->entschluesseln('d', $id, substr($zu, 0, 20)));
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => (new Blockkrypto(Hauptschluessel::erzeugen()))->entschluesseln('d', $id, $zu));
	}

	public function testIdHaengtAnSchluesselUndArt(): void {
		$a = new Blockkrypto(Hauptschluessel::erzeugen());
		$b = new Blockkrypto(Hauptschluessel::erzeugen());
		self::assertNotSame($a->id('d', 'x'), $b->id('d', 'x'));
		self::assertNotSame($a->id('d', 'x'), $a->id('b', 'x'));
		self::assertSame(1, preg_match('/\A[0-9a-f]{64}\z/', $a->id('d', 'x')));
	}

	public function testZuGrosserBlockWirdAbgelehnt(): void {
		$k = new Blockkrypto(Hauptschluessel::erzeugen());
		$this->expectException(\InvalidArgumentException::class);
		$k->verschluesseln('d', str_repeat('0', 64), str_repeat('x', BlockSenke::HOECHSTENS + 1));
	}

	public function testAufgeblaehteDatenSprengenDenSpeicherNicht(): void {
		$bombe = "\x01" . (string)gzcompress(str_repeat("\0", 50 * 1024 * 1024), 9);
		$vorher = memory_get_peak_usage();
		self::assertNull(Kompression::auspacken($bombe, 1024 * 1024));
		self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $vorher);
		self::assertNull(Kompression::auspacken("\x02abc", 100));
		self::assertNull(Kompression::auspacken('', 100));
		self::assertNull(Kompression::auspacken("\x00" . str_repeat('x', 101), 100));
	}

	public function testNotfallschluessel(): void {
		$n = Notfallschluessel::erzeugen();
		$text = $n->text();
		self::assertSame(8, count($n->gruppen()));
		self::assertSame($text, Notfallschluessel::lesen($text)?->text());
		self::assertSame($text, Notfallschluessel::lesen(strtolower(str_replace('-', ' ', $text)))?->text());
		self::assertSame([], Notfallschluessel::falscheGruppen($text));
		self::assertNull(Notfallschluessel::lesen(substr($text, 0, -1)));
		self::assertNull(Notfallschluessel::lesen(''));
		self::assertNull(Notfallschluessel::lesen($text . '!'));
	}

	public function testPruefzeichenFindetTippfehlerUndVertauschteGruppen(): void {
		$zeichen = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
		for ($lauf = 0; $lauf < 20; $lauf++) {
			$g = Notfallschluessel::erzeugen()->gruppen();
			for ($nr = 0; $nr < 8; $nr++) {
				for ($stelle = 0; $stelle < 5; $stelle++) {
					$falsch = $g;
					$alt = strpos($zeichen, $falsch[$nr][$stelle]);
					$falsch[$nr][$stelle] = $zeichen[($alt + random_int(1, 31)) % 32];
					self::assertSame([$nr + 1], Notfallschluessel::falscheGruppen(implode('-', $falsch)));
				}
			}
			if ($g[0] !== $g[1]) {
				self::assertNull(Notfallschluessel::lesen(implode('-', [$g[1], $g[0], ...array_slice($g, 2)])));
			}
		}
	}

	public function testFaecher(): void {
		$haupt = Hauptschluessel::erzeugen();
		$id = Namen::neueId();
		$n = Notfallschluessel::erzeugen();
		$kopf = Kopf::neu($id, 1, [Schluesselfach::mitNotfall($n, $haupt, $id), Schluesselfach::mitPasswort('ein langes Passwort', $haupt, $id)], $haupt);
		$gelesen = Kopf::lesen($kopf->text());
		self::assertTrue($gelesen->echt($haupt));
		self::assertTrue($gelesen->hatPasswort());
		self::assertSame($haupt->bytes(), $gelesen->oeffnen($n)['haupt']->bytes());
		self::assertSame($haupt->bytes(), $gelesen->oeffnen('ein langes Passwort')['haupt']->bytes());
		self::scheitert(AblageFehler::SCHLUESSEL, static fn () => $gelesen->oeffnen('ein falsches Passwort'));
		self::scheitert(AblageFehler::SCHLUESSEL, static fn () => $gelesen->oeffnen(Notfallschluessel::erzeugen()));
		$ohne = $gelesen->mitFach(Schluesselfach::PASSWORT, null, $haupt);
		self::assertFalse($ohne->hatPasswort());
		self::assertTrue($ohne->echt($haupt));
		self::assertFalse(Kopf::lesen(str_replace('"angelegt": 1', '"angelegt": 2', $kopf->text()))->echt($haupt));
		self::assertSame([1, 2], [$gelesen->nummer(), $ohne->nummer()]);
		self::assertFalse(Kopf::lesen(str_replace('"nummer": 1', '"nummer": 9', $kopf->text()))->echt($haupt), 'Die Nummer gehört zum Prüfwert');
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => Kopf::lesen(str_replace('"nummer": 1', '"nummer": 9999999999', $kopf->text())));
	}

	/** Vor das richtige Fach geschobene Fächer dürfen die Rettung nicht verhindern. */
	public function testUntergeschobeneFaecher(): void {
		$haupt = Hauptschluessel::erzeugen();
		$id = Namen::neueId();
		$n = Notfallschluessel::erzeugen();
		$kopf = Kopf::neu($id, 1, [Schluesselfach::mitNotfall($n, $haupt, $id), Schluesselfach::mitPasswort('ein langes Passwort', $haupt, $id)], $haupt);
		$d = json_decode($kopf->text(), true);
		$fremd = Schluesselfach::mitNotfall(Notfallschluessel::erzeugen(), Hauptschluessel::erzeugen(), $id)->alsArray();
		array_unshift($d['faecher'], ['art' => 'passwort', 'speicher' => PHP_INT_MAX], 'kein Fach', $fremd);
		$d['nummer'] = 900000000;
		$auf = Kopf::lesen(json_encode($d, JSON_THROW_ON_ERROR))->oeffnen($n);
		self::assertSame($haupt->bytes(), $auf['haupt']->bytes());
		self::assertTrue($auf['kopf']->echt($haupt));
		self::assertTrue($auf['kopf']->hatPasswort());
		self::assertStringNotContainsString($fremd['huelle'], stripslashes($auf['kopf']->text()));
		self::assertLessThan(900000000, $auf['kopf']->nummer());
		self::scheitert(AblageFehler::SCHLUESSEL, static fn () => $auf['kopf']->oeffnen(Notfallschluessel::erzeugen()));
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function grenzen(): array {
		return [
			'zu wenig Speicher' => [['speicher' => 8 * 1024 * 1024]],
			'mehr als das Doppelte' => [['speicher' => 2 * Schluesselfach::SPEICHER + 1]],
			'sieben Durchgänge' => [['durchgaenge' => 7]],
			'zu viel Speicher' => [['speicher' => 64 * 1024 * 1024 * 1024]],
			'zu wenige Durchgänge' => [['durchgaenge' => 1]],
			'zu viele Durchgänge' => [['durchgaenge' => 1000000]],
			'Speicher als Text' => [['speicher' => '268435456']],
			'kurzes Salz' => [['salz' => 'AAAA']],
			'unbekannte Art' => [['art' => 'hintertuer']],
			'keine Hülle' => [['huelle' => null]],
		];
	}

	/** @param array<string, mixed> $aenderung */
	#[DataProvider('grenzen')]
	public function testVeraenderteArgonWerteWerdenAbgelehnt(array $aenderung): void {
		$d = ['art' => 'passwort', 'salz' => base64_encode(str_repeat('s', 16)), 'speicher' => 268435456, 'durchgaenge' => 3, 'huelle' => base64_encode(str_repeat('h', 72))];
		self::assertSame('passwort', Schluesselfach::ausArray($d)->art());
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => Schluesselfach::ausArray($aenderung + $d));
	}

	public function testUmschlagBindetZweckUndName(): void {
		$u = new Umschlag(Hauptschluessel::erzeugen());
		$zu = $u->schliessen(Umschlag::STAND, 'a', 'Text');
		self::assertSame('Text', $u->oeffnen(Umschlag::STAND, 'a', $zu, 100));
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $u->oeffnen(Umschlag::STAND, 'b', $zu, 100));
		self::scheitert(AblageFehler::BESCHAEDIGT, static fn () => $u->oeffnen(Umschlag::INDEX, 'a', $zu, 100));
	}

	public function testSchluesselErscheinenNichtInAusgaben(): void {
		$h = Hauptschluessel::erzeugen();
		$n = Notfallschluessel::erzeugen();
		$aus = print_r([$h, $n, new Blockkrypto($h), new Umschlag($h)], true);
		self::assertStringNotContainsString($h->bytes(), $aus);
		self::assertStringNotContainsString($h->ableiten(1), $aus);
		self::assertStringNotContainsString($n->gruppen()[0], $aus);
		$this->expectException(\LogicException::class);
		serialize($h);
	}
}
