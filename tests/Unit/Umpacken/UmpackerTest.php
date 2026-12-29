<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Umpacken;

use OCA\Komplettsicherung\Ablage\Aufraeumer;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use PHPUnit\Framework\Attributes\DataProvider;

/** Packs, von denen nur noch wenig gebraucht wird, werden neu gepackt. */
final class UmpackerTest extends Kerntest {
	private const TAG = 86400;
	private const MIB = 1048576;
	/** @var array<string, string> */
	private array $soll = [];

	protected function setUp(): void {
		parent::setUp();
		foreach (['tage' => 1, 'wochen' => 0, 'monate' => 0] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
		$this->einrichten();
		$this->soll = [];
	}

	/** Ein Pack mit sechs Dateien, von denen danach vier verschwinden, und so viele Tage, bis kein Stand sie mehr braucht */
	private function vorbereiten(int $kib = 160): void {
		for ($i = 0; $i < 6; $i++) {
			$inhalt = random_bytes($kib * 1024);
			$this->datei("alice/files/$i.bin", $inhalt);
			if ($i % 3 === 0) {
				$this->soll["daten/alice/files/$i.bin"] = $inhalt;
			}
		}
		$this->tag();
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		$this->tag();
		$this->tag();
		// Hier steht der nächste Durchgang noch bevor
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
	}

	/** @return array<array-key, mixed> */
	private function tag(): array {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertSame(0, $e['pruefung_fehler']);
		return $e['pruefung']['aufraeumen'] ?? [];
	}

	private function allesHeil(): void {
		$this->neuerProzess();
		$namen = $this->dienst(Staende::class)->namen();
		sort($namen);
		foreach ($namen as $s) {
			$da = $this->inhalt($s);
		}
		foreach ($this->soll as $p => $inhalt) {
			self::assertTrue(($da[$p] ?? '') === $inhalt, $p);
		}
	}

	private function belegt(): int {
		return array_sum(array_map(fn (string $n): int => strlen($this->ziel->dateien[$n]), $this->ziel->namen('packs')));
	}

	/** @return list<string> */
	private function protokoll(string $was): array {
		return array_values(array_filter($this->ziel->protokoll, static fn (string $z): bool => str_starts_with($z, $was)));
	}

	public function testPacktUmUndLoeschtErstNachDerFrist(): void {
		$this->vorbereiten();
		$vorher = $this->belegt();
		$this->ziel->protokoll = [];
		$a = $this->tag();
		self::assertSame(1, $a['umpacken']['packs']);
		self::assertSame([], $this->protokoll('loeschen packs/'));
		// Der neue Pack wurde nach dem Schreiben wieder gelesen, und danach kam ein Index
		$letzter = $this->protokoll('schreiben packs/')[count($this->protokoll('schreiben packs/')) - 1];
		$ab = array_search($letzter, $this->ziel->protokoll, true);
		self::assertSame('lesen ' . substr($letzter, 10), $this->ziel->protokoll[$ab + 1]);
		self::assertStringStartsWith('schreiben index/', $this->ziel->protokoll[$ab + 2]);
		$this->allesHeil();
		for ($i = 1; $i < 7; $i++) {
			$this->tag();
			self::assertSame([], $this->protokoll('loeschen packs/'), "Tag $i");
		}
		$this->tag();
		self::assertNotSame([], $this->protokoll('loeschen packs/'));
		self::assertLessThan($vorher - 600000, $this->belegt());
		$this->allesHeil();
		// Ein neu aufgebautes Verzeichnis kennt dieselben Orte
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		$this->allesHeil();
	}

	/** Das Verzeichnis geht verloren, solange alter und neuer Pack am Ziel liegen: Der neue gilt, der alte bleibt vorgemerkt. */
	public function testNeuaufbauWaehrendDerFrist(): void {
		$this->vorbereiten();
		$this->tag();
		$orte = fn (): array => $this->pdo->query('SELECT b.id, p.name FROM ks_block b JOIN ks_lauf_pack p ON p.id = b.pack WHERE p.vorgemerkt = 0 ORDER BY b.id')->fetchAll();
		$vorher = $orte();
		$this->neuerProzess();
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		self::assertSame($vorher, $orte());
		$this->allesHeil();
		for ($i = 0; $i < 10; $i++) {
			$this->tag();
		}
		$this->allesHeil();
		self::assertLessThan(4 * 160 * 1024, $this->belegt());
	}

	public function testUeberhangBleibtKleinUndDasLoeschenGleichmaessig(): void {
		$weg = [];
		$spitze = 0;
		$verkehr = 0;
		for ($tag = 0; $tag < 60; $tag++) {
			// Jeden Tag zwei Dateien neu: eine bleibt, eine lebt einen Tag
			$inhalt = random_bytes(700000);
			$this->datei("alice/files/bleibt-$tag.bin", $inhalt);
			$this->soll["daten/alice/files/bleibt-$tag.bin"] = $inhalt;
			$this->datei('alice/files/taeglich.bin', random_bytes(1500000));
			$a = $this->tag();
			$verkehr += $a['umpacken']['bytes'] ?? 0;
			$weg[] = $a['bytes_geloescht'] ?? 0;
			if ($tag > 30) {
				$gut = 700000 * ($tag + 1) + 3 * 1500000;
				$spitze = max($spitze, $this->belegt() / $gut);
			}
		}
		$this->allesHeil();
		// Ohne Umpacken wäre es mehr als das Zweieinhalbfache. Zwei Wochen täglicher Dateien warten immer auf ihre Frist
		self::assertLessThan(2.1, $spitze);
		self::assertLessThan(60 * 700000, $verkehr);
	}

	#[DataProvider('hindernisse')]
	public function testPacktNichtUm(string $was): void {
		$this->vorbereiten();
		$this->ziel->protokoll = [];
		switch ($was) {
			case 'nur anhaengen':
				$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
				break;
			case 'platz':
				$this->ziel->platz = ['belegt' => 1000 * self::MIB, 'gesamt' => 1200 * self::MIB];
				break;
			case 'blockiert':
				$this->ziel->dateien[$this->ziel->namen('staende')[0]] = 'kaputt';
				break;
		}
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertSame(0, $e['pruefung']['aufraeumen']['umpacken']['packs'] ?? 0);
		foreach ($this->protokoll('schreiben packs/') as $z) {
			self::assertLessThan(100000, strlen($this->ziel->dateien[substr($z, 10)]));
		}
	}

	public static function hindernisse(): array {
		return [['nur anhaengen'], ['platz'], ['blockiert']];
	}

	public function testVollesZielHaeltDasAufraeumenNichtAuf(): void {
		$this->vorbereiten();
		$this->ziel->vollAb = 300000;
		$a = $this->tag();
		self::assertTrue($a['umpacken']['platz']);
		self::assertSame(0, $a['umpacken']['packs']);
		self::assertGreaterThan($this->jetzt - 100, $this->einstellungen['komplettsicherung/gc_zuletzt']);
		$this->allesHeil();
	}

	public function testNichtLesbareBloeckeBleibenUndWerdenGemeldet(): void {
		$this->vorbereiten();
		$packs = $this->ziel->namen('packs');
		usort($packs, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		// Mitten in der ersten der beiden Dateien, die noch gebraucht werden
		$this->ziel->dateien[$packs[0]][500000] = chr(ord($this->ziel->dateien[$packs[0]][500000]) ^ 1);
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertSame([0, 1], [$e['pruefung']['aufraeumen']['umpacken']['packs'], $e['pruefung']['aufraeumen']['umpacken']['beschaedigt']]);
		// Der Pack und die drei Stände, die ihn brauchen: Der Durchgang danach stellt es gleich fest
		self::assertSame(4, $e['pruefung_fehler']);
		self::assertCount(3, $this->dienst(Konfig::class)->beschaedigteStaende());
		self::assertFalse($this->dienst(Konfig::class)->schadenOffen());
		self::assertSame(1, $this->einstellungen['komplettsicherung/voll_noetig']);
		// Die nächste liest alles neu und ersetzt, was fehlt
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$e = $this->sichere();
		self::assertTrue($e['voll']);
		$this->allesHeil();
	}

	/** Das Ziel nennt seine Größe nicht, und nach dem Umpacken passt nichts mehr hinein: Dann gilt wieder der alte Pack, und die Sicherung gelingt. */
	public function testUmpackenVerhindertKeineSicherung(): void {
		$this->vorbereiten();
		self::assertSame(1, $this->tag()['umpacken']['packs']);
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		for ($i = 0; $i < 12; $i++) {
			// Für jede ist Platz, auch ohne dass etwas gelöscht wird, nur nicht neben dem Umgepackten
			$inhalt = random_bytes($i === 0 ? 250000 : 1000);
			$this->datei("alice/files/neu-$i.bin", $inhalt);
			$this->soll["daten/alice/files/neu-$i.bin"] = $inhalt;
			$this->tag();
			$this->allesHeil();
			// Ein neu aufgebautes Verzeichnis findet alles
			$this->dienst(Blockregister::class)->leeren();
			self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
			$this->allesHeil();
		}
	}

	/** Ist gerade ein Stand unlesbar, wird nichts vorgemerkt. Was nach dem Zurücknehmen wieder gebraucht wird, darf trotzdem nicht zum Löschen anstehen. */
	public function testZurueckgenommenNebenEinemUnlesbarenStand(): void {
		$this->vorbereiten();
		self::assertSame(1, $this->tag()['umpacken']['packs']);
		$this->ziel->dateien[$this->ziel->namen('staende')[0]] = 'kaputt';
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		// Passt auch dann nicht hin. Sonst holte ihn die Sicherung selbst zurück
		$this->datei('alice/files/neu.bin', random_bytes(9000000));
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('voll', $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null);
		self::assertNotSame([], $this->dienst(Unerreichbar::class)->gesperrte());
		$epoche = $this->dienst(Konfig::class)->epoche();
		self::assertSame([], $this->pdo->query("SELECT name FROM ks_lauf_pack WHERE vorgemerkt > 0 AND EXISTS (SELECT 1 FROM ks_block b WHERE b.pack = ks_lauf_pack.id AND b.marke IN ($epoche, -$epoche))")->fetchAll());
		unset($this->ziel->dateien[$this->ziel->namen('staende')[0]]);
		$this->allesHeil();
	}

	public function testNeuerPackKommtNichtHeilAn(): void {
		$this->vorbereiten();
		$this->ziel->verdirbt = 300000;
		$a = $this->tag();
		self::assertTrue($a['umpacken']['misslungen']);
		self::assertSame(0, $a['umpacken']['packs']);
		self::assertCount(1, $this->protokoll('loeschen packs/'));
		$this->allesHeil();
	}

	/** @return array<string, array{string}> */
	public static function stellen(): array {
		return ['Ziel, vor der Wirkung' => ['ziel'], 'Ziel, nach der Wirkung' => ['danach'], 'Datenbank' => ['db']];
	}

	/** Der Prozess stirbt an jeder Stelle, während das Umpacken zurückgenommen wird: Der Lauf gelingt danach trotzdem, und nichts geht verloren. */
	#[DataProvider('stellen')]
	public function testStirbtBeimZuruecknehmen(string $was): void {
		$this->vorbereiten(128);
		self::assertSame(1, $this->tag()['umpacken']['packs']);
		$grenze = $this->ziel->belegt() + 50000;
		$inhalt = random_bytes(200000);
		$this->datei('alice/files/neu.bin', $inhalt);
		$this->soll['daten/alice/files/neu.bin'] = $inhalt;
		$fest = $this->festhalten();
		for ($n = 1, $gestorben = true; $gestorben; $n += $was === 'db' && getenv('KS_JEDE_STELLE') !== '1' ? 3 : 1) {
			$this->zurueckZu($fest);
			$this->ziel->grenze = $grenze;
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->neuerProzess();
			$this->ziel->todDanach = $was === 'danach';
			if ($was === 'db') {
				$this->dbTodBei = $n;
			} else {
				$this->ziel->todBei = $n;
			}
			$gestorben = false;
			try {
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			} catch (Tod) {
				$gestorben = true;
			}
			$gestorben = $gestorben || $this->ziel->leben->tot;
			$this->neuerProzess();
			self::assertSame(0, $this->zuEnde($id)['pruefung_fehler'], "$was $n");
			$this->allesHeil();
			$this->dienst(Blockregister::class)->leeren();
			$this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false);
			$this->allesHeil();
			$this->ziel->grenze = null;
			for ($i = 0; $i < 10 && $n % 5 === 1; $i++) {
				$this->tag();
			}
			$this->allesHeil();
		}
		self::assertGreaterThan(20, $n);
		self::vergessen($fest);
	}

	/** Der Prozess stirbt beim Umpacken und beim Löschen danach an jeder Stelle */
	#[DataProvider('stellen')]
	public function testStirbtUeberall(string $was): void {
		$schritt = $was === 'db' && getenv('KS_JEDE_STELLE') !== '1' ? 3 : 1;
		foreach ([1, 9] as $durchgang) {
			$this->tearDown();
			$this->setUp();
			$this->vorbereiten(128);
			for ($i = 1; $i < $durchgang; $i++) {
				$this->tag();
			}
			$fest = $this->festhalten();
			for ($n = 1; ; $n += $schritt) {
				$this->zurueckZu($fest);
				$this->jetzt += self::TAG;
				$this->neuerProzess();
				$id = $this->dienst(Laufdienst::class)->sichern('occ');
				$this->neuerProzess();
				$this->ziel->todDanach = $was === 'danach';
				if ($was === 'db') {
					$this->dbTodBei = $n;
				} else {
					$this->ziel->todBei = $n;
				}
				$gestorben = false;
				try {
					$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
				} catch (Tod) {
					$gestorben = true;
				}
				$gestorben = $gestorben || $this->ziel->leben->tot;
				$this->neuerProzess();
				$e = $this->zuEnde($id);
				self::assertSame(0, $e['pruefung_fehler'], "$was $durchgang/$n " . json_encode($e));
				$this->allesHeil();
				for ($i = 0; $i < 16 && $n % 5 === 1; $i++) {
					$this->tag();
				}
				$this->allesHeil();
				$this->dienst(Blockregister::class)->leeren();
				$this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false);
				$this->allesHeil();
				if ($n % 5 === 1) {
					// Auch der verwaiste Pack eines Abbruchs ist wieder weg
					self::assertLessThan(3 * 128 * 1024, $this->belegt(), "$was $durchgang/$n");
				}
				if (!$gestorben) {
					self::assertGreaterThan(20, $n);
					self::vergessen($fest);
					break;
				}
			}
		}
	}

	/** Große Mengen verteilen sich auf Tage, bei knappem Platz nicht */
	public function testLoeschenInPortionen(): void {
		foreach ([false, true] as $knapp) {
			$this->tearDown();
			$this->setUp();
			for ($i = 0; $i < 14; $i++) {
				$this->datei("alice/files/$i.bin", random_bytes(17 * self::MIB));
			}
			$this->tag();
			for ($i = 0; $i < 14; $i++) {
				unlink($this->daten . "/alice/files/$i.bin");
			}
			$weg = [];
			for ($tag = 0; $tag < 22; $tag++) {
				if ($knapp) {
					$this->ziel->platz = ['belegt' => 95, 'gesamt' => 100];
				}
				$b = $this->tag()['bytes_geloescht'] ?? 0;
				// Eine zweite Sicherung am selben Tag löscht nicht noch eine Portion
				$this->jetzt += 3600;
				$this->neuerProzess();
				$b2 = $this->sichere()['pruefung']['aufraeumen']['bytes_geloescht'] ?? 0;
				$this->jetzt -= 3600;
				if ($b > self::MIB) {
					$weg[] = $b;
					self::assertSame(0, $b2);
				}
			}
			self::assertCount($knapp ? 1 : 4, $weg);
			self::assertGreaterThan(13 * 17 * self::MIB, array_sum($weg));
			self::assertLessThan($knapp ? PHP_INT_MAX : 90 * self::MIB, max($weg));
			self::assertSame(0, $this->dienst(Konfig::class)->merker('gc_rest'));
		}
	}

	public function testKonstantenPassenZusammen(): void {
		$k = (new \ReflectionClass(Aufraeumer::class))->getConstants();
		// Sechs Portionen im Abstand von einem Tag sind fertig, bevor der nächste Durchgang fällig ist
		self::assertLessThan($k['ABSTAND'], $k['PORTIONEN'] * self::TAG);
	}
}
