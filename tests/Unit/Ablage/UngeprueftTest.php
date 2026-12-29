<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Aufbewahrung;
use OCA\Komplettsicherung\Ablage\Blockregister;
use OCA\Komplettsicherung\Ablage\Index;
use OCA\Komplettsicherung\Ablage\Pruefung;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Hilfe\Mehrserver;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Am Ziel fehlt eine Index-Datei und mit ihr ein Pack, den nur sie nannte. Dann fängt jemand dort an, der die Ablage noch nicht kennt: Er kann den
 * Pack nicht vermissen. Bevor er nach den Regeln einen Stand löscht, muss er alle durchgegangen sein, sonst gehen die letzten heilen.
 */
final class UngeprueftTest extends Mehrserver {
	/** @return array<string, array{string, bool, string}> */
	public static function lagen(): array {
		$aus = [];
		foreach (['Index und Pack', 'nur Pack', 'nur Index'] as $was) {
			foreach ([true, false] as $voll) {
				foreach (['derselbe Server', 'neuer Server', 'Datenbank verloren', 'App zurückgesetzt'] as $wer) {
					$aus["$was weg, " . ($voll ? 'Ziel voll' : 'Platz da') . ", $wer"] = [$was, $voll, $wer];
				}
			}
		}
		return $aus;
	}

	private function leereDatenbank(): void {
		$this->pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
		$this->tabellen();
		$this->einstellungen = [];
	}

	private function wechseln(string $wer, string $schluessel): void {
		if ($wer === 'neuer Server') {
			$this->andere['a'] = $this->zustand();
			$this->leereDatenbank();
			$this->daten = $this->wurzel . '/daten-b';
			mkdir($this->daten);
			touch($this->daten . '/.ncdata');
			$this->system = ['datadirectory' => $this->daten, 'instanceid' => 'ocanders'] + $this->system;
			$this->neuerProzess();
			$this->wer = 'b';
			$this->dienst(AblageDienst::class)->verbinden($schluessel);
			$this->datei('alice/files/bleibt.txt', 'bleibt');
			$this->andere['b'] = $this->zustand();
			$this->uebernehmen('b');
			return;
		}
		if ($wer === 'Datenbank verloren') {
			$this->leereDatenbank();
			$this->neuerProzess();
		} elseif ($wer === 'App zurückgesetzt') {
			// Wie occ komplettsicherung:entfernen und wie ein Wechsel des Speichers hin und zurück
			$this->dienst(AblageDienst::class)->vergessen();
			$this->neuerProzess();
		} else {
			return;
		}
		$this->dienst(AblageDienst::class)->verbinden($schluessel);
		$this->neuerProzess();
		self::assertTrue($this->dienst(AblageDienst::class)->besitzer()['hier'] ?? true);
	}

	/** @return list<string> Stände, aus denen sich alles lesen lässt, mit frischem Verzeichnis */
	private function heile(): array {
		$this->dienst(Blockregister::class)->leeren();
		self::assertTrue($this->dienst(Index::class)->abgleichen(new Zeitbudget(null), false)['fertig']);
		$aus = [];
		foreach ($this->dienst(Staende::class)->namen() as $s) {
			try {
				if ($this->inhalt($s) !== []) {
					$aus[] = $s;
				}
			} catch (\Throwable) {
			}
		}
		return $aus;
	}

	#[DataProvider('lagen')]
	public function testErstAlleDurchgehenDannLoeschen(string $was, bool $voll, string $wer): void {
		$this->regeln(60);
		$schluessel = $this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$weg = [];
		$alle = [];
		for ($t = 1; $t <= 12; $t++) {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$this->datei('alice/files/taeglich.bin', random_bytes(50000));
			if ($t === 3) {
				$this->datei('alice/files/x.bin', random_bytes(400000));
			}
			$vorher = [...$this->ziel->namen('packs'), ...$this->ziel->namen('index')];
			$alle[] = $this->sichere()['stand'];
			if ($t === 3) {
				$weg = array_diff([...$this->ziel->namen('packs'), ...$this->ziel->namen('index')], $vorher);
			}
		}
		unlink($this->daten . '/alice/files/x.bin');
		foreach ($weg as $n) {
			if ($was === 'Index und Pack' || str_starts_with($n, $was === 'nur Pack' ? 'packs/' : 'index/')) {
				unset($this->ziel->dateien[$n]);
			}
		}
		$this->wechseln($wer, $schluessel);
		// Aufbewahrung wie voreingestellt
		foreach (['tage', 'wochen', 'monate'] as $k) {
			unset($this->einstellungen['komplettsicherung/aufbewahren_' . $k]);
		}
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$this->datei('alice/files/gross.bin', random_bytes(500000));
		if ($voll) {
			$this->ziel->grenze = $this->ziel->belegt() + 60000;
		}
		for ($t = 0; $t < 3; $t++) {
			$this->versuche();
			$this->jetzt += self::TAG;
			$this->neuerProzess();
		}
		$this->ziel->grenze = null;
		self::assertSame(0, $this->dienst(Konfig::class)->merker('stand_ungeprueft'));
		$heile = $this->heile();
		if ($was === 'nur Index' || !$voll) {
			// Der Pack liegt noch da und wird nachgelesen, oder es sind neue heile Stände dazugekommen: Dann darf auch einer der alten nach den Regeln gehen
			self::assertGreaterThanOrEqual(Aufbewahrung::MINDESTENS, count($heile));
			return;
		}
		// Heil waren nur die beiden ältesten
		self::assertSame([], array_diff([$alle[0], $alle[1]], $heile));
	}

	/** @return array<string, array{bool, int}> */
	public static function gescheitert(): array {
		return ['kein Lauf' => [false, 0], 'ein gescheiterter' => [false, 1], 'drei gescheiterte' => [false, 3], 'erst gelungen' => [true, 0], 'erst gelungen, dann gescheitert' => [true, 2]];
	}

	/**
	 * Nach der Übernahme fehlt erst ein Pack samt Index-Datei und dann ein Stand, und dazwischen gelingt keine Sicherung: Der nächste vollständige Durchgang ergänzt, was die
	 * Übersicht bis dahin nicht wissen konnte.
	 */
	#[DataProvider('gescheitert')]
	public function testNachUebernahmeErgaenztEsDerNaechsteDurchgang(bool $gelungen, int $scheitern): void {
		$this->regeln(60);
		$schluessel = $this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$weg = [];
		$alle = [];
		for ($t = 1; $t <= 6; $t++) {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			if ($t === 3) {
				$this->datei('alice/files/x.bin', random_bytes(400000));
			} elseif ($t === 6) {
				unlink($this->daten . '/alice/files/x.bin');
			}
			$vorher = [...$this->ziel->namen('packs'), ...$this->ziel->namen('index')];
			$alle[] = $this->sichere()['stand'];
			$weg = $t === 3 ? array_diff([...$this->ziel->namen('packs'), ...$this->ziel->namen('index')], $vorher) : $weg;
		}
		$this->wechseln('neuer Server', $schluessel);
		$this->regeln(60);
		$tag = function (): ?string {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			$this->datei('alice/files/taeglich.bin', random_bytes(50000));
			return $this->versuche();
		};
		if ($gelungen) {
			self::assertNull($tag());
		}
		$scheitere = function () use ($tag, $scheitern): void {
			$this->ziel->voll = true;
			for ($i = 0; $i < $scheitern; $i++) {
				self::assertSame('voll', $tag());
			}
			$this->ziel->voll = false;
		};
		$scheitere();
		$this->ziel->dateien = array_diff_key($this->ziel->dateien, array_flip($weg), ['staende/' . $alle[1] => 1]);
		$scheitere();
		// Zwei Sicherungen, spätestens die zweite geht alles durch
		self::assertNull($tag());
		self::assertNull($tag());
		$beschaedigt = $this->dienst(Konfig::class)->beschaedigteStaende();
		sort($beschaedigt);
		self::assertSame([$alle[2], $alle[3], $alle[4]], $beschaedigt);
		self::assertArrayHasKey($alle[1], $this->dienst(Unerreichbar::class)->gesperrte());
	}

	/** @return array<string, array{int}> */
	public static function volleTage(): array {
		return ['nie voll' => [0], 'ein Tag' => [1], 'drei Tage' => [3]];
	}

	/**
	 * Übernahme am vollen Ziel, jeder Index und die Schadensliste sind weg. Alles lesen heißt dann: erst auflisten, denn bis dahin kennt der neue Server keinen einzigen
	 * Pack, und ohne Packs ist sofort alles gelesen.
	 */
	#[DataProvider('volleTage')]
	public function testOhneIndexErstAuflistenDannAllesLesen(int $tage): void {
		$this->regeln(60);
		$schluessel = $this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$this->sichere();
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		$vorher = $this->ziel->namen('packs');
		$this->datei('alice/files/x.bin', random_bytes(400000));
		$stand = $this->sichere()['stand'];
		foreach (array_diff($this->ziel->namen('packs'), $vorher) as $p) {
			if (strlen($this->ziel->dateien[$p]) > 300000) {
				$this->ziel->dateien[$p][1000] = $this->ziel->dateien[$p][1000] === 'a' ? 'b' : 'a';
			}
		}
		unlink($this->daten . '/alice/files/x.bin');
		foreach ([...$this->ziel->namen('index'), ...$this->ziel->namen('schaeden')] as $n) {
			unset($this->ziel->dateien[$n]);
		}
		$this->wechseln('neuer Server', $schluessel);
		$this->regeln(60);
		$this->ziel->voll = true;
		for ($i = 0; $i < $tage; $i++) {
			$this->jetzt += self::TAG;
			$this->neuerProzess();
			self::assertSame('voll', $this->versuche());
		}
		$this->ziel->voll = false;
		$this->jetzt += self::TAG;
		$this->neuerProzess();
		self::assertNull($this->versuche());
		self::assertSame([$stand], $this->dienst(Konfig::class)->beschaedigteStaende());
	}

	/** Eine Auflistung sieht nur eine Menge unbekannter Packs auf einmal an. Solange noch welche fehlen, ist nicht alles gelesen. */
	public function testAllesGelesenErstWennAllesBekanntIst(): void {
		$this->einrichten();
		$this->datei('alice/files/bleibt.txt', 'bleibt');
		$this->sichere();
		$k = $this->dienst(Konfig::class);
		$k->merken('alles_lesen', $this->jetzt);
		foreach ([1 => $this->jetzt, 0 => 0] as $rest => $soll) {
			$k->feldMerken('pruefung', ['auflistung' => ['rest' => $rest]]);
			for ($st = [], $fertig = false; !$fertig; ['fertig' => $fertig, 'stand' => $st] = $this->dienst(Pruefung::class)->lesen($st, true));
			self::assertSame($soll, $k->merker('alles_lesen'));
		}
	}
}
