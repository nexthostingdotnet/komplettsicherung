<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Baumflicker;
use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BaumSchreiber;
use OCA\Komplettsicherung\Tests\Hilfe\RamBloecke;
use PHPUnit\Framework\TestCase;

final class BaumTest extends TestCase {
	/** @return array<string, mixed> */
	private static function eintrag(string $name, array $mehr = []): array {
		return $mehr + ['name' => $name, 'art' => 'datei', 'groesse' => 5, 'mtime' => 10, 'ctime' => 11, 'inode' => 12, 'rechte' => 0644, 'bloecke' => [hash('sha256', $name)],
			'listen' => [], 'baum' => null, 'zahl' => 0, 'verweis' => null, 'unsicher' => false];
	}

	public function testHinUndZurueck(): void {
		$b = new RamBloecke();
		$s = new BaumSchreiber($b);
		$alle = [self::eintrag('123'), self::eintrag('Zeile' . "\n" . 'zwei'), self::eintrag('b', ['art' => 'link', 'verweis' => '../x', 'bloecke' => []]), self::eintrag("\xff\xfe", ['unsicher' => true])];
		foreach ($alle as $e) {
			$s->hinzu($e);
		}
		$gelesen = iterator_to_array((new BaumLeser($b))->eintraege($s->fertig()), false);
		self::assertSame(array_column($alle, 'name'), array_column($gelesen, 'name'));
		self::assertSame('../x', $gelesen[2]['verweis']);
		self::assertTrue($gelesen[3]['unsicher']);
		self::assertSame($alle[0]['bloecke'], $gelesen[0]['bloecke']);
	}

	public function testGrossesVerzeichnisWirdGeteiltUndEineAenderungTrifftNurEinenTeil(): void {
		$b = new RamBloecke();
		$bauen = static function (?int $anders) use ($b): string {
			$s = new BaumSchreiber($b);
			for ($i = 0; $i < 20000; $i++) {
				$s->hinzu(self::eintrag(sprintf('%06d', $i), ['groesse' => $i === $anders ? 99 : 5]));
			}
			return $s->fertig();
		};
		$eins = $bauen(null);
		$vorher = count($b->bloecke);
		self::assertGreaterThan(8, $vorher);
		$zwei = $bauen(777);
		self::assertSame($vorher + 2, count($b->bloecke));
		self::assertCount(20000, iterator_to_array((new BaumLeser($b))->eintraege($zwei), false));
		self::assertNotSame($eins, $zwei);
	}

	public function testWiederaufnahmeMittendrin(): void {
		$b = new RamBloecke();
		$ganz = new BaumSchreiber($b);
		$geteilt = new BaumSchreiber($b);
		for ($i = 0; $i < 5000; $i++) {
			$ganz->hinzu(self::eintrag(sprintf('%05d', $i)));
			$geteilt->hinzu(self::eintrag(sprintf('%05d', $i)));
			if ($i % 700 === 0) {
				$geteilt = BaumSchreiber::aus($b, json_decode((string)json_encode($geteilt->stand()), true));
			}
		}
		self::assertSame($ganz->fertig(), $geteilt->fertig());
	}

	public function testFlickenAendertNurDieStelle(): void {
		$b = new RamBloecke();
		$innen = new BaumSchreiber($b);
		$innen->hinzu(self::eintrag('a'));
		$innen->hinzu(self::eintrag('weg'));
		$aussen = new BaumSchreiber($b);
		$aussen->hinzu(self::eintrag('7', ['art' => 'ordner', 'bloecke' => [], 'baum' => $innen->fertig(), 'groesse' => 10, 'zahl' => 2]));
		$aussen->hinzu(self::eintrag('c'));
		$r = (new Baumflicker(new BaumLeser($b), $b))->flicken($aussen->fertig(), ['7' => ['kinder' => ['a' => ['neu' => self::eintrag('a', ['groesse' => 50])], 'weg' => ['neu' => null]]]]);
		self::assertSame(['groesse' => 55, 'zahl' => 2], ['groesse' => $r['groesse'], 'zahl' => $r['zahl']]);
		$l = new BaumLeser($b);
		self::assertSame(50, $l->finden($r['baum'], ['7', 'a'])['groesse'] ?? null);
		self::assertNull($l->finden($r['baum'], ['7', 'weg']));
		self::assertNotNull($l->finden($r['baum'], ['c']));
	}

	public function testBoeseVerzeichnisseWerdenAbgelehnt(): void {
		$zeile = static fn (string $n): string => (string)json_encode(['n' => $n, 'a' => 'd', 'g' => 1, 'b' => []]) . "\n";
		foreach ([
			'Ausbruch' => Baumformat::kopf('baum') . $zeile('..'),
			'Schrägstrich' => Baumformat::kopf('baum') . $zeile('a/../../etc/passwd'),
			'Punkt' => Baumformat::kopf('baum') . $zeile('.'),
			'Nullbyte' => Baumformat::kopf('baum') . $zeile("a\0b"),
			'leer' => Baumformat::kopf('baum') . $zeile(''),
			'doppelt' => Baumformat::kopf('baum') . $zeile('a') . $zeile('a'),
			'falsche Reihenfolge' => Baumformat::kopf('baum') . $zeile('b') . $zeile('a'),
			'falsche Block-ID' => Baumformat::kopf('baum') . '{"n":"a","a":"d","b":["../../x"]}' . "\n",
			'Ordner ohne Baum' => Baumformat::kopf('baum') . '{"n":"a","a":"o"}' . "\n",
			'kein JSON' => Baumformat::kopf('baum') . "O:8:\"stdClass\":0:{}\n",
			'falscher Kopf' => "{\"ks\":\"liste\"}\n",
			'kein Kopf' => 'x',
		] as $was => $block) {
			$b = new RamBloecke();
			$id = $b->ablegen('b', $block);
			try {
				iterator_to_array((new BaumLeser($b))->eintraege($id), false);
				self::fail($was);
			} catch (AblageFehler $e) {
				self::assertSame(AblageFehler::BESCHAEDIGT, $e->getMessage(), $was);
			}
		}
	}
}
