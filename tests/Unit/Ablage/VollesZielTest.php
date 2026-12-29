<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\Aufbewahrung;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Command\Pruefen;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Ist der Speicher voll, gelingt keine Sicherung, und erst danach würde aufgeräumt: Aus dieser Falle muss die App selbst herausfinden. */
final class VollesZielTest extends Mehrserver {
	protected function setUp(): void {
		parent::setUp();
		$this->regeln(1);
		$this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		// Was immer gebraucht wird, liegt nicht mit den täglichen Dateien zusammen
		$this->sichere();
	}

	/** @return array{string, string|null, array<array-key, mixed>} Zustand, Fehler, Ergebnis */
	private function tag(int $bytes = 200000): array {
		$this->datei('alice/files/taeglich.bin', random_bytes($bytes));
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$l = $this->dienst(Laufablage::class)->lesen($id);
		return [$l['zustand'] ?? '', $l['fehler'] ?? null, $l['ergebnis'] ?? []];
	}

	/** Bis morgen die ersten Packs gelöscht werden dürfen */
	private function bisReif(): void {
		do {
			self::assertSame('fertig', $this->tag()[0]);
			$seit = (int)$this->pdo->query('SELECT MIN(vorgemerkt) FROM ks_lauf_pack WHERE vorgemerkt > 0')->fetchColumn();
		} while ($seit === 0 || $seit + 7 * self::TAG > $this->jetzt + self::TAG);
	}

	private function heil(): void {
		$this->neuerProzess();
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			self::assertSame('bleibt', $this->inhalt($s)['daten/alice/files/bleibt.txt']);
		}
	}

	/** Reife Packs liegen da, aber die Tagesportion ließe sie liegen: Die nächste Sicherung löscht sie und gelingt. */
	public function testReifePacksMachenPlatz(): void {
		$this->bisReif();
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		[$zustand, $fehler, $e] = $this->tag();
		self::assertSame(['fertig', null], [$zustand, $fehler]);
		self::assertTrue($e['vollstaendig']);
		$this->heil();
	}

	/** Mit einer Index-Datei ging verloren, wo ein Verzeichnis liegt. Aufgelistet wird sonst nach der Sicherung, und die gelingt hier wochenlang nicht. */
	public function testAmVollenZielWirdErstNachgesehenWasDortLiegt(): void {
		$this->regeln(60);
		$this->datei('alice/files/einmalig.bin', $x = random_bytes(300000));
		$this->tag();
		$erster = max($this->dienst(Staende::class)->namen());
		$index = $this->ziel->namen('index');
		$this->tag();
		$zweiter = max($this->dienst(Staende::class)->namen());
		$weg = array_diff($this->ziel->namen('index'), $index);
		self::assertCount(1, $weg);
		unlink($this->daten . '/alice/files/einmalig.bin');
		for ($i = 0; $i < 3; $i++) {
			$this->tag();
		}
		// Nur der zweite Stand braucht die Datei noch
		$this->dienst(Laufablage::class)->standWeg([$erster]);
		$this->dienst(Staende::class)->loeschen($erster);
		unset($this->ziel->dateien[array_values($weg)[0]]);
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Verzeichnis::class)->laden(new Zeitbudget(null)));
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		for ($i = 0; $i < 30; $i++) {
			$aus[] = $this->tag()[1];
		}
		// Länger als die Frist für eine unlesbare Stelle
		self::assertSame(array_fill(0, 20, 'voll'), array_slice($aus, 0, 20));
		$this->neuerProzess();
		self::assertSame($x, $this->inhalt($zweiter)['daten/alice/files/einmalig.bin']);
	}

	/** Noch ist nichts reif. Es bleibt beim Fehler, aber die Frist läuft, und nach einer Woche geht es weiter. */
	public function testFindetVonSelbstHeraus(): void {
		for ($i = 0; $i < 4; $i++) {
			self::assertSame('fertig', $this->tag()[0]);
		}
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		$tage = 0;
		do {
			[$zustand, $fehler] = $this->tag();
			self::assertGreaterThanOrEqual(Aufbewahrung::MINDESTENS, count($this->dienst(Staende::class)->namen()));
			self::assertContains([$zustand, $fehler], [['fehler', 'voll'], ['fertig', null]]);
		} while ($zustand !== 'fertig' && ++$tage < 12);
		self::assertSame('fertig', $zustand);
		self::assertGreaterThan(0, $tage);
		$this->heil();
	}

	/** Nicht einmal der neue Index passt noch hin: Dann zuerst die Packs, und der Index kommt gleich danach. */
	public function testOhnePlatzFuerDenIndex(): void {
		$this->bisReif();
		$this->ziel->grenze = $this->ziel->belegt() + 200;
		$packs = $this->ziel->namen('packs');
		[$zustand] = $this->tag();
		self::assertSame('fertig', $zustand);
		self::assertNotSame([], array_diff($packs, $this->ziel->namen('packs')));
		$this->heil();
		// Ein neuer Server findet alles und vermisst nichts
		$this->dienst(Blockregister::class)->leeren();
		$this->ziel->grenze = null;
		[, , $e] = $this->tag();
		self::assertSame(0, $e['pruefung_fehler']);
	}

	/** @return array<string, array{bool}> */
	public static function sperren(): array {
		return ['keine Sperre dort' => [false], 'eine alte liegt noch dort' => [true]];
	}

	/** Kein Byte mehr frei: Nicht einmal die Sperre passt hin, und trotzdem muss etwas gelöscht werden dürfen. */
	#[DataProvider('sperren')]
	public function testKeinByteFrei(bool $alte): void {
		$this->regeln(6);
		for ($i = 0; $i < 6; $i++) {
			self::assertSame('fertig', $this->tag()[0]);
		}
		$this->regeln(1);
		if ($alte) {
			$this->ziel->dateien['sperre.json'] = json_encode(['marke' => str_repeat('a', 32), 'zeit' => $this->jetzt - self::TAG], JSON_THROW_ON_ERROR);
		}
		$this->ziel->grenze = $this->ziel->belegt();
		$voll = 0;
		while ($this->tag()[0] !== 'fertig') {
			self::assertLessThan(12, ++$voll, 'bleibt für immer voll');
		}
		self::assertGreaterThan(0, $voll);
		self::assertArrayNotHasKey('sperre.json', $this->ziel->dateien);
		$this->ziel->grenze = null;
		self::assertSame('fertig', $this->tag()[0]);
		$this->heil();
	}

	/** Die Mindestzahl bleibt, auch wenn alles voll ist */
	public function testNieUnterDieMindestzahl(): void {
		$this->regeln(9);
		for ($i = 0; $i < 5; $i++) {
			$this->tag();
		}
		$this->regeln(0);
		$this->ziel->grenze = $this->ziel->belegt() + 1000;
		for ($i = 0; $i < 10; $i++) {
			$this->tag();
			self::assertGreaterThanOrEqual(Aufbewahrung::MINDESTENS, count($this->dienst(Staende::class)->namen()));
		}
		$this->heil();
	}

	/** Ein Pack mit einer großen Datei, die jeder Stand braucht, ist beschädigt, und die Prüfung hat es gemeldet. */
	private function schadenInJedemStand(int $staende): string {
		$this->regeln(60);
		$x = random_bytes(3000000);
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/x.bin', $x);
		for ($i = 0; $i < $staende; $i++) {
			$this->tag(900000);
			if ($i === 0) {
				$neu = array_values(array_diff($this->ziel->namen('packs'), $vorher));
				usort($neu, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
			}
		}
		$this->ziel->dateien[$neu[0]][1500000] = chr(ord($this->ziel->dateien[$neu[0]][1500000]) ^ 1);
		// Der Stand aus setUp() kennt x.bin noch nicht
		$erster = min($this->dienst(Staende::class)->namen());
		$this->dienst(Laufablage::class)->standWeg([$erster]);
		$this->dienst(Staende::class)->loeschen($erster);
		$this->neuerProzess();
		$this->setzen(IFactory::class, $this->sprachen());
		self::assertSame(1, $this->dienst(Pruefen::class)->run(new ArrayInput(['--alles' => true]), new BufferedOutput()));
		self::assertCount($staende, $this->dienst(Konfig::class)->beschaedigteStaende());
		return $x;
	}

	/** Ist kein Stand mehr heil, geht für Platz auch kein beschädigter weg: Sie sind alles, was es gibt. */
	public function testFuerPlatzWirdOhneHeileNichtsGeloescht(): void {
		$x = $this->schadenInJedemStand(10);
		$staende = $this->ziel->namen('staende');
		self::assertCount(10, $staende);
		$this->regeln(1);
		$this->ziel->grenze = $this->ziel->belegt() + 100000;
		for ($i = 0; $i < 4; $i++) {
			self::assertSame(['fehler', 'voll'], array_slice($this->tag(900000), 0, 2));
			self::assertSame($staende, $this->ziel->namen('staende'));
		}
		// Mit Platz heilt die nächste Sicherung sie, und danach gelten wieder die Regeln
		$this->ziel->grenze = null;
		for ($i = 0; $i < 3; $i++) {
			self::assertSame('fertig', $this->tag(900000)[0]);
		}
		$this->neuerProzess();
		$namen = $this->dienst(Staende::class)->namen();
		self::assertCount(Aufbewahrung::MINDESTENS, $namen);
		foreach ($namen as $s) {
			self::assertSame($x, $this->inhalt($s)['daten/alice/files/x.bin']);
		}
	}

	/** Auch nach den Regeln geht erst wieder ein Stand weg, wenn es drei heile gibt: Ein beschädigter ist vielleicht doch noch lesbar. */
	public function testOhneDreiHeileLoeschenAuchDieRegelnNichts(): void {
		$this->schadenInJedemStand(6);
		unlink($this->daten . '/alice/files/x.bin');
		$this->regeln(1);
		foreach ([7, 8] as $n) {
			self::assertSame('fertig', $this->tag()[0]);
			self::assertCount($n, $this->ziel->namen('staende'));
		}
		$this->tag();
		$this->tag();
		$this->neuerProzess();
		self::assertCount(Aufbewahrung::MINDESTENS, $this->dienst(Staende::class)->namen());
		self::assertSame([], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** Die volle Sicherung, die einen Schaden heilen würde, passt nicht hin. Was reif ist, darf trotzdem weg, sonst bliebe es dabei. */
	public function testSchadenAmVollenZielKommtWiederFrei(): void {
		$x = $this->schadenInJedemStand(4);
		// Zwölf Tage lang wurde viel überflüssig
		$this->regeln(1);
		$this->ziel->grenze = null;
		$weg = array_slice($this->dienst(Staende::class)->namen(), 1);
		$da = $this->ziel->belegt();
		$this->ziel->grenze = $da + 300000;
		self::assertNotSame([], $weg);
		foreach ($weg as $s) {
			$this->dienst(Laufablage::class)->standWeg([$s]);
			$this->dienst(Staende::class)->loeschen($s);
		}
		$this->ziel->grenze = $da + 2500000;
		$tage = 0;
		while ($this->tag(900000)[0] !== 'fertig') {
			self::assertLessThan(10, ++$tage, 'bleibt für immer voll');
			self::assertSame(1, $this->dienst(Konfig::class)->merker('voll_noetig'));
		}
		self::assertGreaterThan(5, $tage, 'nicht vor der Frist');
		$this->neuerProzess();
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			self::assertSame($x, $this->inhalt($s)['daten/alice/files/x.bin']);
		}
	}

	public function testNurAnhaengenRaeumtAuchDannNichtAuf(): void {
		$this->bisReif();
		$this->einstellungen['komplettsicherung/nur_anhaengen'] = true;
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		$da = [...$this->ziel->namen('packs'), ...$this->ziel->namen('staende')];
		self::assertSame(['fehler', 'voll'], array_slice($this->tag(), 0, 2));
		self::assertSame([], array_diff($da, array_keys($this->ziel->dateien)));
	}

	/** @return array<string, array{int}> */
	public static function stellen(): array {
		return array_map(static fn (int $n): array => [$n], range(1, 121, 5));
	}

	/** Stirbt der Prozess irgendwo beim Platzschaffen, geht es beim nächsten Mal weiter. */
	#[DataProvider('stellen')]
	public function testAbbruchBeimPlatzschaffen(int $stelle): void {
		$this->bisReif();
		$this->ziel->grenze = $this->ziel->belegt() + 50000;
		$this->datei('alice/files/taeglich.bin', random_bytes(200000));
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->ziel->todBei = $stelle;
		$this->ziel->todDanach = $stelle % 2 === 0;
		try {
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		} catch (\Throwable) {
		}
		$this->jetzt += 3600;
		$this->neuerProzess();
		self::assertTrue($this->zuEnde($id)['vollstaendig']);
		$this->heil();
	}
}
