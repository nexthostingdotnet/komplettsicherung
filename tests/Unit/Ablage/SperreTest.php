<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Sperre;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

final class SperreTest extends Kerntest {
	private function fremd(int $zeit): void {
		$this->ziel->dateien['sperre.json'] = (string)json_encode(['marke' => str_repeat('a', 32), 'zeit' => $zeit]);
	}

	private function belegt(): bool {
		try {
			$this->dienst(Sperre::class)->nehmen();
			return false;
		} catch (AblageFehler $e) {
			self::assertSame(AblageFehler::BELEGT, $e->getMessage());
			return true;
		}
	}

	public function testFremdeSperreGiltDreissigMinuten(): void {
		$this->einrichten();
		$this->fremd($this->jetzt);
		self::assertTrue($this->belegt());
		$this->jetzt += 1799;
		self::assertTrue($this->belegt());
		$this->jetzt += 1;
		self::assertFalse($this->belegt());
	}

	public function testUhrDerAnderenSeiteGehtWeitVor(): void {
		$this->einrichten();
		$this->fremd($this->jetzt + 10 * 365 * 86400);
		self::assertTrue($this->belegt());
		$this->jetzt += 1700;
		self::assertTrue($this->belegt());
		$this->jetzt += 200;
		self::assertFalse($this->belegt());
	}

	/** Die eigene Uhr geht eine Stunde vor, der andere arbeitet: Seine Sperre sieht alt aus, ändert sich aber noch. */
	public function testEigeneUhrGehtVor(): void {
		$this->einrichten();
		for ($i = 0; $i < 12; $i++) {
			$this->fremd($this->jetzt - 3600);
			self::assertTrue($this->belegt());
			$this->jetzt += 300;
			$this->neuerProzess();
		}
		// Er hat aufgehört
		$this->jetzt += 600;
		self::assertFalse($this->belegt());
	}

	/** Wer nach dem Hinsehen seine Uhr zurückstellt, wartet deshalb nicht länger. */
	public function testEigeneUhrZurueckgestellt(): void {
		$this->einrichten();
		$this->fremd($this->jetzt - 80000);
		self::assertTrue($this->belegt());
		$this->jetzt -= 7200;
		self::assertFalse($this->belegt());
	}

	public function testSehrAlteSperreGiltSofortNichtMehr(): void {
		$this->einrichten();
		$this->fremd($this->jetzt - 86400);
		self::assertFalse($this->belegt());
	}

	/** Der Speicher ist langsam. Auch beim Prüfen, Zählen und Löschen bleibt die Sperre frisch, sonst übernähme ein anderer mitten darin. */
	public function testBleibtFrischBisZumEnde(): void {
		foreach (['tage' => 1, 'wochen' => 0, 'monate' => 0] as $k => $v) {
			$this->einstellungen['komplettsicherung/aufbewahren_' . $k] = $v;
		}
		$this->einrichten();
		// Bis Packs reif sind
		for ($seit = 0; $seit === 0 || $seit + 7 * 86400 > $this->jetzt + 86400; $seit = (int)$this->pdo->query('SELECT MIN(vorgemerkt) FROM ks_lauf_pack WHERE vorgemerkt > 0')->fetchColumn()) {
			for ($o = 0; $o < 5; $o++) {
				$this->datei("alice/files/o$o/taeglich.bin", random_bytes(20000));
			}
			$this->jetzt += 86400;
			$this->neuerProzess();
			$this->sichere();
		}
		$this->datei('alice/files/o1/taeglich.bin', random_bytes(20000));
		$this->jetzt += 86400;
		$this->neuerProzess();
		$aeltest = 0;
		$jedes = function () use (&$jedes, &$aeltest): void {
			$this->jetzt += 60;
			$da = json_decode($this->ziel->dateien['sperre.json'] ?? 'null', true);
			$aeltest = max($aeltest, is_array($da) ? $this->jetzt - $da['zeit'] : 0);
			$this->ziel->beiAufruf = [1, $jedes];
		};
		$this->ziel->beiAufruf = [1, $jedes];
		$e = $this->sichere();
		self::assertGreaterThan(0, $e['pruefung']['aufraeumen']['packs_geloescht']);
		self::assertLessThan(1800, $aeltest);
	}

	public function testNachAbbruchErkenntSieSichWieder(): void {
		$this->einrichten();
		self::assertFalse($this->belegt());
		$this->neuerProzess();
		self::assertFalse($this->belegt());
	}

	public function testErneuernMerktUebernahme(): void {
		$this->einrichten();
		$s = $this->dienst(Sperre::class);
		$s->nehmen();
		$this->jetzt += 301;
		$s->erneuern();
		self::assertStringContainsString((string)$this->jetzt, $this->ziel->dateien['sperre.json']);
		$this->fremd($this->jetzt);
		$this->jetzt += 301;
		$this->expectException(AblageFehler::class);
		$s->erneuern();
	}

	public function testFreigebenLaesstFremdeSperreLiegen(): void {
		$this->einrichten();
		$s = $this->dienst(Sperre::class);
		$s->nehmen();
		$this->fremd($this->jetzt);
		$s->freigeben();
		self::assertArrayHasKey('sperre.json', $this->ziel->dateien);
	}

	public function testUnsinnInDerSperreBlockiertNicht(): void {
		$this->einrichten();
		$this->ziel->dateien['sperre.json'] = str_repeat('[', 4000);
		self::assertFalse($this->belegt());
	}

	/** Papierkorb am Ziel voll: Überschreiben und Löschen gehen nicht. Eine liegen gebliebene Sperre hält keinen Lauf auf. */
	public function testNichtErsetzbareSperreBlockiertNicht(): void {
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		self::assertSame([], $this->sichere()['hinweise']);
		$this->ziel->papierkorb = 0;
		$e = $this->sichere();
		// Die neue Sperre ließ sich schreiben, aber nicht mehr löschen
		self::assertContains('sperre_alt', $e['hinweise']);
		self::assertArrayHasKey('sperre.json', $this->ziel->dateien);
		foreach ([60, 60, 86400, 86400] as $spaeter) {
			$this->jetzt += $spaeter;
			$this->neuerProzess();
			$e = $this->sichere();
			self::assertTrue($e['vollstaendig']);
			self::assertSame(['sperre_alt', 'aufraeumen_aufgeschoben'], $e['hinweise']);
			self::assertFalse($this->dienst(Sperre::class)->gehalten());
		}
		// Fremd: hält ihre 30 Minuten, danach nicht mehr. Auch eine unbrauchbare Datei hält nichts auf
		$this->fremd($this->jetzt);
		$this->neuerProzess();
		self::assertTrue($this->belegt());
		$this->jetzt += 1800;
		self::assertFalse($this->belegt());
		$this->neuerProzess();
		self::assertTrue($this->sichere()['vollstaendig']);
		$this->ziel->dateien['sperre.json'] = 'Unsinn';
		$this->neuerProzess();
		self::assertTrue($this->sichere()['vollstaendig']);
		$this->ziel->papierkorb = null;
		$this->neuerProzess();
		self::assertSame([], $this->sichere()['hinweise']);
		self::assertArrayNotHasKey('sperre.json', $this->ziel->dateien);
	}

	/** Ohne Platz für die Sperre darf gelöscht werden, aber wer inzwischen seine hinschreibt, hat Vorrang. */
	public function testOhnePlatzFuerDieSperre(): void {
		$this->einrichten();
		$this->ziel->voll = true;
		$s = $this->dienst(Sperre::class);
		$s->nehmen();
		self::assertTrue($s->gehalten());
		self::assertTrue($s->knapp());
		$this->ziel->voll = false;
		$this->jetzt++;
		$s->erneuern();
		self::assertFalse($s->knapp());
		self::assertArrayHasKey('sperre.json', $this->ziel->dateien);
		$s->freigeben();
		$this->ziel->voll = true;
		$s->nehmen();
		$this->fremd($this->jetzt);
		$this->jetzt++;
		try {
			$s->erneuern();
			self::fail('nicht bemerkt');
		} catch (AblageFehler $e) {
			self::assertSame(AblageFehler::BELEGT, $e->getMessage());
		}
		self::assertFalse($s->gehalten());
		self::assertFalse($s->knapp());
	}

	public function testErneuernBeiVollemPapierkorb(): void {
		$this->einrichten();
		$s = $this->dienst(Sperre::class);
		$s->nehmen();
		self::assertTrue($s->gehalten());
		$this->ziel->papierkorb = 0;
		$this->jetzt += 301;
		$s->erneuern();
		self::assertFalse($s->gehalten());
		$this->ziel->papierkorb = null;
		$this->jetzt += 301;
		$s->erneuern();
		self::assertTrue($s->gehalten());
	}

	public function testVermietungNurEinmal(): void {
		$eins = $this->dienst(Vermietung::class);
		self::assertTrue($eins->nehmen());
		$zwei = new Vermietung($this->dienst(\OCP\IDBConnection::class), $this->dienst(\OCA\Komplettsicherung\Quelle\Nextcloudpfade::class), $this->dienst(\OCP\AppFramework\Utility\ITimeFactory::class));
		self::assertFalse($zwei->nehmen());
		self::assertTrue($zwei->belegt());
		$eins->freigeben();
		self::assertTrue($zwei->nehmen());
		$zwei->freigeben();
		self::assertFalse($zwei->belegt());
	}

	public function testVermietungAufAnderemRechner(): void {
		$v = $this->dienst(Vermietung::class);
		self::assertTrue($v->nehmen());
		$v->freigeben();
		$this->pdo->exec("UPDATE ks_lauf_miete SET marke = 'x', rechner = 'anderer', ablauf = " . ($this->jetzt + 600));
		self::assertFalse($v->nehmen());
		$this->jetzt += 600;
		self::assertTrue($v->nehmen());
		// Ein anderer übernimmt: Der erste merkt es beim Verlängern und fasst nichts mehr an
		$this->pdo->exec("UPDATE ks_lauf_miete SET marke = 'y'");
		$this->jetzt += 100;
		$this->expectExceptionMessage(LaufFehler::VERMIETUNG_VERLOREN);
		$v->verlaengern();
	}

	public function testFremdeSperreAmZielLaesstDenLaufWarten(): void {
		$this->einrichten();
		$this->fremd($this->jetzt);
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('ablage_belegt', $this->dienst(Laufablage::class)->offen()['fehler'] ?? null);
		self::assertStringContainsString('aaaa', $this->ziel->dateien['sperre.json']);
		$this->jetzt += 1800;
		self::assertTrue($this->zuEnde($id)['vollstaendig']);
	}
}
