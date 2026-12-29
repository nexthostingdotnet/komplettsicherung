<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Besitz;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Aufraeumer;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Schaden;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Standpruefung;
use OCA\Komplettsicherung\Ablage\Verweisgang;
use OCA\Komplettsicherung\Ablage\Verzeichnis;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;

/**
 * Der neue Server b soll einen Stand zurückholen, während a weiter in die Ablage sichert. Packt a um, liegt dasselbe woanders: Das ist kein Schaden.
 */
final class StandpruefungTest extends Mehrserver {
	/** @var array<string, string> die Ablage, wie b sie beim Verbinden sah */
	private array $damals = [];
	private string $stand = '';

	protected function setUp(): void {
		parent::setUp();
		$schluessel = $this->einrichten();
		$this->regeln(1);
		for ($i = 0; $i < 6; $i++) {
			$this->datei("alice/files/$i.bin", random_bytes(150000));
		}
		$this->tag();
		$this->damals = $this->ziel->dateien;

		$this->neuerProzess();
		$this->andere['a'] = $this->zustand();
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->einstellungen = [];
		$this->daten = $this->wurzel . '/daten-b';
		mkdir($this->daten);
		touch($this->daten . '/.ncdata');
		$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'ocandersb'] + $this->system;
		$this->neuerProzess();
		$this->wer = 'b';
		$this->dienst(AblageDienst::class)->verbinden($schluessel);
		self::assertTrue($this->dienst(Verzeichnis::class)->laden(new Zeitbudget(null)));

		$this->ist('a');
		$packs = $this->ziel->namen('packs');
		foreach ([1, 2, 4, 5] as $i) {
			unlink($this->daten . "/alice/files/$i.bin");
		}
		$um = 0;
		for ($i = 0; $i < 14; $i++) {
			$this->datei('alice/files/taeglich.bin', random_bytes(300000));
			$um += $this->tag()['umpacken']['packs'] ?? 0;
		}
		self::assertGreaterThan(0, $um);
		self::assertNotSame([], array_diff($packs, $this->ziel->namen('packs')), 'ein alter Pack ist gelöscht');
		$this->stand = $this->dienst(Staende::class)->namen()[0];
		$this->ist('b');
	}

	/** @return array<array-key, mixed> */
	private function tag(): array {
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		return $this->sichere()['pruefung']['aufraeumen'] ?? [];
	}

	private function fehlt(): bool {
		return $this->dienst(Standpruefung::class)->fehltEtwas($this->stand, $this->dienst(Staende::class)->lesen($this->stand));
	}

	public function testUmgepacktIstNichtBeschaedigt(): void {
		self::assertFalse($this->fehlt());
		self::assertFalse($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		self::assertNotSame([], $this->inhalt($this->stand));
	}

	/** Umgepackt und gelöscht wird genau zwischen dem Laden des Verzeichnisses und der Auflistung */
	public function testUmgepacktWaehrendDerPruefung(): void {
		$stand = $this->dienst(Staende::class)->lesen($this->stand);
		$heute = $this->ziel->dateien;
		$wechsel = function () use ($heute): void {
			$this->ziel->dateien = $heute;
		};
		$pruefung = new class($this->dienst(Pruefung::class), $wechsel) extends Pruefung {
			public function __construct(
				private Pruefung $echt,
				private \Closure $wechsel,
			) {
			}
			public function auflisten(array $stand): array {
				($this->wechsel)();
				return $this->echt->auflisten($stand);
			}
		};
		// Bis zum Wechsel liegt dort noch, was b kennt, dazu schon der neue Stand
		$this->ziel->dateien = $this->damals + array_filter($heute, static fn (string $n): bool => str_starts_with($n, 'staende/'), ARRAY_FILTER_USE_KEY);
		$p = new Standpruefung($this->dienst(AblageDienst::class), $this->dienst(Verzeichnis::class), $pruefung, $this->dienst(Verweisgang::class), $this->dienst(Blockregister::class), $this->dienst(Schaden::class), $this->dienst(Konfig::class), $this->dienst(Aufraeumer::class));
		self::assertFalse($p->fehltEtwas($this->stand, $stand));
		self::assertFalse($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		self::assertNotSame([], $this->inhalt($this->stand));
	}

	/** Mit frischem Verzeichnis bleibt echter Schaden Schaden, auch beim zweiten Nachsehen */
	public function testEchterSchadenBleibt(): void {
		$packs = $this->ziel->namen('packs');
		usort($packs, fn (string $a, string $b): int => strlen($this->ziel->dateien[$b]) <=> strlen($this->ziel->dateien[$a]));
		unset($this->ziel->dateien[$packs[0]]);
		self::assertTrue($this->fehlt());
		self::assertTrue($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		$this->neuerProzess();
		self::assertTrue($this->fehlt());
	}

	/** Ein angehaltenes Aufräumen auf dem Server, der hier sichert: Was der Stand braucht, steht zum Löschen an, liegt aber noch dort */
	public function testWasNurZumLoeschenAnstehtFehltNicht(): void {
		$this->ist('a');
		$k = $this->dienst(Konfig::class);
		$k->schadenMelden();
		$this->pdo->exec('UPDATE ks_lauf_pack SET zustand = ' . Blockregister::WEG . ', vorgemerkt = 1');
		$k->merken('gc_rest', 1);
		$this->neuerProzess();
		self::assertFalse($this->fehlt());
		self::assertFalse($this->dienst(Konfig::class)->standBeschaedigt($this->stand));
		self::assertSame([], $this->dienst(Blockregister::class)->zuLoeschen(), 'darüber wird neu entschieden');
	}
}
