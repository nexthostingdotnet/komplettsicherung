<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use OCA\Komplettsicherung\Ziel\ZielFehler;

final class LoeschenTest extends Kerntest {
	private const TAG = 86400;

	protected function setUp(): void {
		parent::setUp();
		foreach (['tage' => 1, 'wochen' => 0, 'monate' => 0] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
		$this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
	}

	/** Je Tag eine Sicherung mit einer täglich neuen großen Datei */
	private function tage(int $zahl): array {
		$e = [];
		for ($i = 0; $i < $zahl; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(200000));
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$e = $this->sichere();
			self::assertSame(0, $e['pruefung_fehler']);
		}
		return $e;
	}

	/** Alles lesbar? */
	private function alleStaendeHeil(): void {
		$this->neuerProzess();
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			self::assertSame('bleibt', $this->inhalt($s)['daten/alice/files/bleibt.txt']);
		}
	}

	public function testErstVormerkenDannNachSiebenTagenLoeschen(): void {
		$this->tage(7);
		self::assertCount(3, $this->dienst(Staende::class)->namen());
		$loeschen = static fn (array $p): array => array_values(array_filter($p, static fn (string $z): bool => str_starts_with($z, 'loeschen packs/')));
		self::assertSame([], $loeschen($this->ziel->protokoll));
		$vorher = count($this->ziel->namen('packs'));
		$erste = null;
		for ($tag = 8; $tag < 30; $tag++) {
			$this->tage(1);
			if ($erste === null && $loeschen($this->ziel->protokoll) !== []) {
				$erste = $tag;
			}
		}
		self::assertGreaterThanOrEqual(8, $erste);
		self::assertLessThan($vorher + 45, count($this->ziel->namen('packs')));
		$this->alleStaendeHeil();
		// Verzeichnis und Ziel stimmen überein, auch nach neuem Aufbau aus dem Ziel
		$this->dienst(Blockregister::class)->leeren();
		$this->tage(1);
		$this->alleStaendeHeil();
	}

	public function testVollerPapierkorbVerschiebtNurDasAufraeumen(): void {
		$this->tage(5);
		$this->ziel->papierkorb = 0;
		for ($i = 0; $i < 12; $i++) {
			$e = $this->tage(1);
			self::assertTrue($e['vollstaendig']);
			self::assertContains('aufraeumen_aufgeschoben', $e['hinweise']);
		}
		// nichts verloren, nichts gelöscht
		self::assertGreaterThanOrEqual(15, count($this->dienst(Staende::class)->namen()));
		$this->alleStaendeHeil();
		$this->ziel->papierkorb = null;
		self::assertSame([], $this->tage(1)['hinweise']);
		self::assertCount(3, $this->dienst(Staende::class)->namen());
		$vorher = count($this->ziel->namen('packs'));
		$this->tage(16);
		self::assertLessThan($vorher, count($this->ziel->namen('packs')));
		$this->alleStaendeHeil();
	}

	/** Der Papierkorb hat jeden Tag Platz für eine andere Zahl von Löschungen: Es bricht an jeder Stelle einmal ab. */
	/** Der Prozess stirbt, gleich nachdem ein Stand am Ziel gelöscht ist: Er gilt danach nicht als verschwunden. */
	public function testAbbruchNachDemLoeschenEinesStands(): void {
		$geloescht = 0;
		for ($n = 1; ; $n++) {
			$this->tearDown();
			$this->setUp();
			$this->tage(3);
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$vorher = $this->ziel->namen('staende');
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->ziel->aufrufe = 0;
			$this->ziel->todBei = $n;
			$this->ziel->todDanach = true;
			try {
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			} catch (Tod) {
			}
			$geloescht += array_diff($vorher, $this->ziel->namen('staende')) === [] ? 0 : 1;
			$tot = $this->ziel->leben->tot;
			$this->neuerProzess();
			self::assertSame(0, $this->zuEnde($id)['pruefung_fehler'], (string)$n);
			if (!$tot) {
				break;
			}
		}
		self::assertGreaterThan(1, $geloescht);
	}

	public function testAbbruchMittenImLoeschen(): void {
		mt_srand(7);
		$aufgeschoben = 0;
		for ($tag = 0; $tag < 70; $tag++) {
			$this->ziel->papierkorb = mt_rand(0, 9);
			$aufgeschoben += in_array('aufraeumen_aufgeschoben', $this->tage(1)['hinweise'], true) ? 1 : 0;
			$this->ziel->papierkorb = null;
			// Ein neu aus dem Ziel aufgebautes Verzeichnis muss jederzeit alle Stände lesen können
			if ($tag % 9 === 4) {
				$this->dienst(Blockregister::class)->leeren();
			}
			$this->alleStaendeHeil();
		}
		self::assertGreaterThan(20, $aufgeschoben);
		$this->tage(18);
		self::assertCount(3, $this->dienst(Staende::class)->namen());
		self::assertLessThan(50, count($this->ziel->namen('packs')));
		self::assertCount(1, $this->ziel->namen('loeschen'));
		$this->alleStaendeHeil();
	}

	/** Nach einem Neuaufbau gilt die ursprüngliche Frist, auch wenn alte Listen am Ziel liegen geblieben sind. */
	public function testVormerkungenUeberstehenAbgelehntesLoeschen(): void {
		$this->tage(8);
		$lies = fn (): array => array_map('intval', array_column($this->pdo->query('SELECT name, vorgemerkt FROM ks_lauf_pack WHERE vorgemerkt > 0')->fetchAll(), 'vorgemerkt', 'name'));
		$vorher = $lies();
		self::assertNotSame([], $vorher);
		$this->jetzt += 100;
		$this->ziel->papierkorb = 0;
		$this->neuerProzess();
		$this->dienst(AblageDienst::class);
		try {
			$this->dienst(Index::class)->vormerkungenSchreiben($this->jetzt);
			self::fail('kein Fehler');
		} catch (ZielFehler $e) {
			self::assertSame(ZielFehler::VOLL, $e->getMessage());
		}
		self::assertCount(2, $this->ziel->namen('loeschen'));
		$this->dienst(Blockregister::class)->leeren();
		$this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false);
		self::assertEquals($vorher, array_intersect_key($lies(), $vorher));
	}

	public function testVollesZielIstEinFehler(): void {
		$this->tage(1);
		$this->datei('alice/files/neu.bin', random_bytes(200000));
		$this->ziel->voll = true;
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$l = $this->dienst(Laufablage::class)->lesen($id);
		self::assertSame(['fehler', 'voll'], [$l['zustand'] ?? null, $l['fehler'] ?? null]);
	}

	/** Die Antwort auf das erste Schreiben ging verloren, der zweite Versuch gilt dem Ziel als Überschreiben. */
	public function testGleicherInhaltSchonDaIstKeinFehler(): void {
		$a = $this->dienst(AblageDienst::class)->ablage();
		$a->ziel->schreiben('packs/aa/x', 'Inhalt');
		$this->ziel->papierkorb = 0;
		$a->ziel->schreiben('packs/aa/x', 'Inhalt');
		$this->expectExceptionMessage(ZielFehler::VOLL);
		$a->ziel->schreiben('packs/aa/x', 'Anders');
	}

	public function testNurAnhaengenLoeschtNie(): void {
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->tage(20);
		self::assertCount(20, $this->dienst(Staende::class)->namen());
		self::assertSame([], array_values(array_filter($this->ziel->protokoll, static fn (string $z): bool => str_starts_with($z, 'loeschen '))));
	}

	/** Was nach der Frist gilt, steht in UnerreichbarTest */
	public function testUnlesbarerStandVerhindertJedesLoeschenVonPacks(): void {
		$this->tage(2);
		$s = $this->ziel->namen('staende')[0];
		$this->ziel->dateien[$s] = strrev($this->ziel->dateien[$s]);
		for ($i = 0; $i < 14; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(1000));
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			self::assertGreaterThan(0, $this->sichere()['pruefung_fehler']);
		}
		self::assertSame([], array_values(array_filter($this->ziel->protokoll, static fn (string $z): bool => str_starts_with($z, 'loeschen packs/'))));
		self::assertArrayHasKey($s, $this->ziel->dateien);
	}

	public function testWiederGebrauchterPackWirdNichtGeloescht(): void {
		$inhalt = random_bytes(200000);
		$this->datei('alice/files/kommt-wieder.bin', $inhalt);
		$this->tage(1);
		unlink($this->daten . '/alice/files/kommt-wieder.bin');
		$this->tage(9);
		// inzwischen vorgemerkt; vor Ablauf der Frist taucht der Inhalt wieder auf
		$this->datei('alice/files/kommt-wieder.bin', $inhalt);
		$e = $this->tage(12);
		$this->neuerProzess();
		self::assertSame($inhalt, $this->inhalt($e['stand'])['daten/alice/files/kommt-wieder.bin']);
	}
}
