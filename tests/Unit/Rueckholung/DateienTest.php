<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Rueckholung\Ganz\DateiHolung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\Ordnertausch;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;
use OCA\Komplettsicherung\Tests\Echt\TestStaende;
use OCA\Komplettsicherung\Tests\Ordner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateienTest extends TestCase {
	use Ordner;

	private TestAblage $ablage;
	/** @var list<string> */
	private array $luecken = [];

	protected function setUp(): void {
		$this->ablage = new TestAblage($this->ordner() . '/ablage');
	}

	private function baum(array ...$eintraege): string {
		return $this->ablage->ablegen('b', json_encode(array_map(static fn (array $e): array => ['name' => base64_encode($e['name'])] + $e
			+ ['art' => 'datei', 'groesse' => 0, 'mtime' => 1000, 'rechte' => 0644, 'bloecke' => [], 'baum' => null], $eintraege), JSON_THROW_ON_ERROR));
	}

	private function holen(string $baum): string {
		$ziel = $this->ordner() . '/ziel';
		(new DateiHolung($this->ablage, new TestStaende($this->ordner() . '/ablage', $this->ablage), function (string $p, string $g): void {
			$this->luecken[] = $g . ':' . $p;
		}, static function (): void {
		}))->holen($baum, $ziel, 'data', static fn (string $n): bool => $n !== 'nein');
		return $ziel;
	}

	public function testHolt(): void {
		$b1 = $this->ablage->ablegen('d', 'Hallo ');
		$b2 = $this->ablage->ablegen('d', 'Welt');
		$innen = $this->baum(['name' => 'ü 😀.txt', 'groesse' => 10, 'rechte' => 04777, 'bloecke' => [$b1, $b2]], ['name' => 'leer'],
			['name' => 'kaputt', 'groesse' => 6, 'bloecke' => [str_repeat('a', 64)]], ['name' => 'kurz', 'groesse' => 99, 'bloecke' => [$b1]], ['name' => 'verweis', 'art' => 'link']);
		$z = $this->holen($this->baum(['name' => 'o', 'art' => 'ordner', 'baum' => $innen, 'rechte' => 0755], ['name' => 'nein'],
			['name' => 'weg', 'art' => 'ordner', 'baum' => str_repeat('b', 64)]));
		self::assertSame('Hallo Welt', file_get_contents($z . '/o/ü 😀.txt'));
		self::assertSame([0777, 1000], [fileperms($z . '/o/ü 😀.txt') & 07777, filemtime($z . '/o/ü 😀.txt')], 'ohne Setuid, mit alter Zeit');
		self::assertSame(['leer', 'ü 😀.txt'], array_values(array_diff(scandir($z . '/o'), ['.', '..'])));
		self::assertFileDoesNotExist($z . '/nein');
		self::assertSame(['beschaedigt:data/o/kaputt', 'beschaedigt:data/o/kurz', 'verweis:data/o/verweis', 'beschaedigt:data/weg'], $this->luecken);
	}

	/** @return iterable<string, array{string}> */
	public static function ausbrueche(): iterable {
		yield 'nach oben' => ['..'];
		yield 'Pfad' => ['../../etc/cron.d/x'];
		yield 'absolut' => ['/etc/x'];
		yield 'Null' => ["a\0b"];
		yield 'leer' => [''];
		yield 'zu lang' => [str_repeat('a', 256)];
	}

	#[DataProvider('ausbrueche')]
	public function testKeinAusbruch(string $name): void {
		$this->expectExceptionMessage(GanzFehler::NAME);
		$this->holen($this->baum(['name' => $name]));
	}

	public function testDoppelterNameFolgtKeinemVerweis(): void {
		$draussen = $this->ordner() . '/draussen';
		mkdir($draussen);
		mkdir($this->ordner() . '/ziel');
		symlink($draussen, $this->ordner() . '/ziel/o');
		try {
			$this->holen($this->baum(['name' => 'o', 'art' => 'ordner', 'baum' => $this->baum(['name' => 'x'])]));
			self::fail('Verweis verfolgt');
		} catch (GanzFehler) {
		}
		self::assertSame(['.', '..'], scandir($draussen));
	}

	public function testBaumInSichSelbst(): void {
		$b = $this->baum(['name' => 'x']);
		for ($i = 0; $i < 402; $i++) {
			$b = $this->baum(['name' => 'o', 'art' => 'ordner', 'baum' => $b]);
		}
		$this->expectException(GanzFehler::class);
		$this->holen($b);
	}

	/** Nach jedem denkbaren Abbruch mitten im Tauschen führen beide Wege ans Ziel */
	public function testTauschNachJedemAbbruch(): void {
		for ($abbruch = 0; $abbruch <= 6; $abbruch++) {
			foreach (['hin', 'zurueck'] as $weg) {
				$o = $this->ordner() . "/t$abbruch$weg";
				$t = ['ziel' => "$o/ziel", 'neu' => "$o/neu", 'vorher' => "$o/vorher", 'namen_alt' => ['a', 'b', 'c'], 'namen_neu' => ['b', 'c', 'd']];
				mkdir("$o/ziel", 0700, true);
				mkdir("$o/neu");
				foreach (['a', 'b', 'c', 'bleibt'] as $n) {
					file_put_contents("$o/ziel/$n", "alt $n");
				}
				foreach (['b', 'c', 'd'] as $n) {
					file_put_contents("$o/neu/$n", "neu $n");
				}
				mkdir("$o/vorher");
				$schritte = [['ziel', 'a', 'vorher'], ['ziel', 'b', 'vorher'], ['ziel', 'c', 'vorher'], ['neu', 'b', 'ziel'], ['neu', 'c', 'ziel'], ['neu', 'd', 'ziel']];
				foreach (array_slice($schritte, 0, $abbruch) as [$von, $n, $nach]) {
					rename("$o/$von/$n", "$o/$nach/$n");
				}
				$lage = static function () use ($o): array {
					$aus = [];
					foreach (array_diff(scandir("$o/ziel"), ['.', '..']) as $n) {
						$aus[$n] = file_get_contents("$o/ziel/$n");
					}
					return $aus;
				};
				if ($weg === 'hin') {
					Ordnertausch::hin($t);
					self::assertSame(['b' => 'neu b', 'bleibt' => 'alt bleibt', 'c' => 'neu c', 'd' => 'neu d'], $lage(), "Abbruch $abbruch");
				}
				Ordnertausch::zurueck($t);
				self::assertSame(['a' => 'alt a', 'b' => 'alt b', 'bleibt' => 'alt bleibt', 'c' => 'alt c'], $lage(), "Abbruch $abbruch, $weg");
				self::assertSame(['.', '..', 'b', 'c', 'd'], scandir("$o/neu"));
			}
		}
	}

	public function testLoeschenFolgtKeinemVerweis(): void {
		$o = $this->ordner();
		mkdir("$o/weg/tief", 0700, true);
		mkdir("$o/bleibt");
		touch("$o/bleibt/x");
		symlink("$o/bleibt", "$o/weg/tief/v");
		Ordnertausch::loeschen("$o/weg");
		self::assertDirectoryDoesNotExist("$o/weg");
		self::assertFileExists("$o/bleibt/x");
	}

	public function testProtokoll(): void {
		$p = new Protokoll($this->ordner());
		$p->sperren();
		$p->anfangen(['zustand' => 'vorbereiten', 'lauf' => 'x']);
		$p->merken(['zustand' => 'bereit']);
		$q = new Protokoll($this->ordner());
		self::assertTrue($q->inArbeit());
		try {
			$q->sperren();
			self::fail('zweimal gesperrt');
		} catch (GanzFehler $e) {
			self::assertSame(GanzFehler::LAEUFT, $e->getMessage());
		}
		$p->freigeben();
		$q->sperren();
		self::assertSame(['bereit', 'x'], [$q->text('zustand'), $q->text('lauf')]);
		$q->freigeben();
		self::assertSame(0700, fileperms($p->ordner()) & 0777);
	}
}
