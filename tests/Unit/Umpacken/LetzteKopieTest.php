<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Umpacken;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Gegenprobe;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\PackDatei;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Zwei Packs wurden in einen neuen umgepackt, das volle Ziel nimmt es zurück, und dann geht einer der alten verloren. Was in ihm lag, steht heil noch im
 * neuen, und nur dort.
 */
final class LetzteKopieTest extends Mehrserver {
	/** @var array<string, string> Dateien, die in jedem Stand stehen müssen */
	private array $soll = [];
	private string $schluessel = '';

	protected function setUp(): void {
		parent::setUp();
		$this->regeln(1);
		$this->schluessel = $this->einrichten();
	}

	/** @return array{string, ?string} Zustand und Fehler */
	private function lauf(int $spaeter = self::TAG): array {
		$this->jetzt += $spaeter;
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$l = $this->dienst(Laufablage::class)->lesen($id);
		return [$l['zustand'] ?? '', $l['fehler'] ?? null];
	}

	/** @return array<string, true> Blöcke in diesem Pack, wie er sie selbst nennt */
	private function inhaltVon(string $datei): array {
		return array_fill_keys(array_column(PackDatei::verzeichnisLesen($this->dienst(AblageDienst::class)->ablage(), basename($datei), strlen($this->ziel->dateien[$datei])), 1), true);
	}

	/** @return array{alt: list<string>, neu: string, index: list<string>} index = die Dateien, die es vor dem Umpacken gab */
	private function zurueckgenommen(): array {
		foreach ([1, 2] as $pack) {
			for ($i = 0; $i < 4; $i++) {
				$x = random_bytes(150000);
				$this->datei("alice/files/$pack$i.bin", $x);
				if ($i % 2 === 0) {
					$this->soll["daten/alice/files/$pack$i.bin"] = $x;
				}
			}
			self::assertSame('fertig', $this->lauf()[0]);
		}
		foreach (['11', '13', '21', '23'] as $n) {
			unlink($this->daten . "/alice/files/$n.bin");
		}
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = $this->jetzt + 5 * self::TAG;
		for ($i = 0; $i < 3; $i++) {
			self::assertSame('fertig', $this->lauf()[0]);
		}
		$index = $this->ziel->namen('index');
		$this->einstellungen['komplettsicherung/gc_zuletzt'] = 0;
		$this->einstellungen['komplettsicherung/umpacken_zuletzt'] = 0;
		self::assertSame('fertig', $this->lauf()[0]);
		$alt = $this->pdo->query("SELECT name FROM ks_lauf_pack WHERE nr LIKE '>%' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
		self::assertCount(2, $alt);
		$neu = (string)$this->pdo->query("SELECT name FROM ks_lauf_pack WHERE name LIKE (SELECT substr(MIN(nr), 2) || '%' FROM ks_lauf_pack WHERE nr LIKE '>%')")->fetchColumn();
		// Ab hier bleibt jeder Stand
		$this->regeln(60);
		$this->ziel->grenze = $this->ziel->belegt() + 100;
		$this->datei('alice/files/neu.bin', random_bytes(300000));
		self::assertSame(['fehler', 'voll'], $this->lauf());
		self::assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM ks_block WHERE pack = (SELECT id FROM ks_lauf_pack WHERE name = '$neu')")->fetchColumn());
		return ['alt' => $alt, 'neu' => $neu, 'index' => $index];
	}

	private function vorgemerkt(string $pack): bool {
		return (int)$this->pdo->query("SELECT vorgemerkt FROM ks_lauf_pack WHERE name = '$pack'")->fetchColumn() > 0;
	}

	/** Was wieder gilt, ist nicht mehr vorgemerkt, auch nicht am Ziel, sobald dort wieder etwas hinpasst. */
	public function testNichtLaengerVorgemerkt(): void {
		$u = $this->zurueckgenommen();
		self::assertSame([false, false], array_map($this->vorgemerkt(...), $u['alt']));
		$this->ziel->grenze = null;
		self::assertSame('fertig', $this->lauf()[0]);
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		self::assertSame([false, false], array_map($this->vorgemerkt(...), $u['alt']));
	}

	/** Steht ein Block in zwei Index-Dateien, gilt die neueste. Ihr Name muss das sagen, auch in derselben Sekunde und nach dem Zurückstellen der Uhr. */
	public function testIndexNamenInDerReihenfolge(): void {
		$r = $this->dienst(Blockregister::class);
		$block = [['d', str_repeat('a', 64), 0, 100]];
		for ($i = 0; $i < 12; $i++) {
			$this->jetzt -= $i === 8 ? 5 * self::TAG : 0;
			$r->packEintragen($name = Namen::neueId(), 200, null, [], false);
			$r->zurueckholen($name, $block, true);
			self::assertFalse($this->dienst(Index::class)->schreibenNeue());
			self::assertTrue($this->dienst(Index::class)->schreibenNeue());
		}
		$namen = $sortiert = $this->ziel->namen('index');
		sort($sortiert);
		self::assertSame($sortiert, $namen);
		$r->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		self::assertSame($name, $r->finden(str_repeat('a', 64))['pack'] ?? null);
	}

	/** Trägt ein gebrauchter Pack doch noch eine Vormerkung und fehlt, wird er nicht still vergessen. */
	public function testGebrauchtUndVorgemerktFehlt(): void {
		$u = $this->zurueckgenommen();
		$this->pdo->exec("UPDATE ks_lauf_pack SET vorgemerkt = $this->jetzt WHERE name = '{$u['alt'][0]}'");
		unset($this->ziel->dateien[Namen::pack($u['alt'][0])]);
		for ($st = [], $fertig = false; !$fertig; ['fertig' => $fertig, 'stand' => $st] = $this->dienst(Pruefung::class)->auflisten($st));
		self::assertSame(Blockregister::FEHLT, $this->dienst(Blockregister::class)->packLage($u['alt'][0])['zustand']);
		self::assertTrue($this->dienst(Konfig::class)->schadenOffen());
	}

	/** Fehlt einem Stand etwas, wartet auch ein geleerter Pack die ganze Frist: Erst danach steht fest, dass ihn wirklich keiner braucht. */
	public function testNachEinemSchadenMitFrist(): void {
		$this->datei('alice/files/anderes.bin', random_bytes(30000));
		self::assertSame('fertig', $this->lauf()[0]);
		$anderes = $this->ziel->namen('packs');
		usort($anderes, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		$u = $this->zurueckgenommen();
		unlink($this->daten . '/alice/files/anderes.bin');
		unset($this->ziel->dateien[$anderes[0]]);
		$this->ziel->grenze = $this->ziel->belegt() + 20000;
		for ($t = 0; $t < 6; $t++) {
			$this->lauf();
			self::assertNotSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
			self::assertContains(Namen::pack($u['neu']), $this->ziel->namen('packs'), "Tag $t");
		}
		for ($t = 0; $t < 4; $t++) {
			$this->lauf();
		}
		self::assertNotContains(Namen::pack($u['neu']), $this->ziel->namen('packs'));
	}

	/** Unmittelbar vor dem Löschen: Kennt das Verzeichnis einen heilen Block darin nicht und fehlt einem Stand etwas, bleibt der Pack. */
	public function testUnbekannterBlock(): void {
		$u = $this->zurueckgenommen();
		$neu = $this->ziel->dateien[Namen::pack($u['neu'])];
		$darf = fn (bool $schaden): bool => $this->dienst(Gegenprobe::class)->darfWeg($u['neu'], strlen($neu), 1, $schaden);
		self::assertTrue($darf(true), 'alle Blöcke gelten in den alten');
		$b = PackDatei::verzeichnisLesen($this->dienst(AblageDienst::class)->ablage(), $u['neu'], strlen($neu))[0];
		$this->pdo->exec("DELETE FROM ks_block WHERE id = '$b[1]'");
		self::assertFalse($darf(true));
		self::assertTrue($darf(false));
		$this->ziel->dateien[Namen::pack($u['neu'])][$b[2] + 20] = chr(ord($neu[$b[2] + 20]) ^ 1);
		self::assertTrue($darf(true), 'hier ist nichts zu bewahren');
	}

	/** @return iterable<string, array{string, string, int, int}> */
	public static function lagen(): iterable {
		foreach (['derselbe', 'überholte Sicht', 'Datenbank verloren'] as $wer) {
			foreach (['Pack', 'Pack und sein Index', 'Pack und Index des neuen', 'Pack und jeder Index'] as $was) {
				foreach ([0, 1] as $welcher) {
					yield "$wer, $was, $welcher" => [$wer, $was, $welcher, 20000];
					yield "$wer, $was, $welcher, ganz voll" => [$wer, $was, $welcher, 100];
				}
			}
		}
	}

	#[DataProvider('lagen')]
	public function testBleibt(string $wer, string $was, int $welcher, int $frei): void {
		$u = $this->zurueckgenommen();
		$noetig = $this->inhaltVon(Namen::pack($u['neu']));
		$alle = $this->dienst(Staende::class)->namen();
		self::assertGreaterThan(1, count($alle));
		// Auch keine neue Sicherung kann sie ersetzen
		foreach (['10', '12', '20', '22'] as $n) {
			unlink($this->daten . "/alice/files/$n.bin");
		}
		unset($this->ziel->dateien[Namen::pack($u['alt'][$welcher])]);
		foreach ($this->ziel->namen('index') as $n) {
			if ($was === 'Pack und jeder Index' || ($was !== 'Pack' && in_array($n, $u['index'], true) === ($was === 'Pack und sein Index'))) {
				unset($this->ziel->dateien[$n]);
			}
		}
		// Ein neuer Index passt jetzt wieder hin oder auch der nicht, eine Sicherung auf keinen Fall
		$this->ziel->grenze = $this->ziel->belegt() + $frei;
		if ($wer === 'überholte Sicht') {
			$this->dienst(Konfig::class)->merken('sicht_alt', 1);
		} elseif ($wer === 'Datenbank verloren') {
			$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
			$this->tabellen();
			$this->einstellungen = [];
			$this->regeln(60);
			$this->neuerProzess();
			$this->dienst(AblageDienst::class)->verbinden($this->schluessel);
		}
		for ($t = 0; $t < 25; $t++) {
			if ($t === 6) {
				$this->ziel->grenze = null;
			}
			$this->lauf($t % 3 === 0 ? 3600 : self::TAG);
			$da = [];
			foreach ($this->ziel->namen('packs') as $n) {
				$da += $this->inhaltVon($n);
			}
			self::assertSame([], array_diff_key($noetig, $da), "Lauf $t");
			if ($frei > 1000) {
				self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende(), "Lauf $t: gleich aus dem neuen zurückgeholt");
			}
		}
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
		foreach ($alle as $s) {
			$da = $this->inhalt($s);
			foreach ($this->soll as $p => $inhalt) {
				self::assertTrue(($da[$p] ?? '') === $inhalt, $p);
			}
		}
	}
}
