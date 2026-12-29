<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Event\AblageVergessen;
use OCA\Komplettsicherung\Event\Speicherfehler;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Quelle\Dateileser;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\Tod;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use PHPUnit\Framework\Attributes\DataProvider;

/** Der Prozess stirbt an jeder einzelnen Stelle, an der er mit dem Ziel oder der Datenbank spricht. */
final class AbbruchTest extends Kerntest {
	/**
	 * Bei der Datenbank nur jede siebte Stelle; KS_JEDE_STELLE=1 nimmt alle (rund zwei Minuten).
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function stellen(): array {
		return ['Ziel, vor der Wirkung' => ['ziel', 1], 'Ziel, nach der Wirkung' => ['danach', 1], 'Datenbank' => ['db', getenv('KS_JEDE_STELLE') === '1' ? 1 : 7]];
	}

	private function dateienAnlegen(): void {
		$this->datei('alice/files/a.txt', str_repeat('Inhalt ', 1000));
		$this->datei('alice/files/b/c.bin', random_bytes(300000));
		$this->datei('alice/files/b/d.bin', random_bytes(1000));
		$this->datei('bob/files/e.txt', 'e');
	}

	#[DataProvider('stellen')]
	public function testStirbtUeberall(string $was, int $schrittweite): void {
		for ($n = 1; ; $n += $schrittweite) {
			$this->tearDown();
			$this->setUp();
			$this->einrichten();
			$this->dateienAnlegen();
			$vorher = $this->sichere();
			$this->jetzt += 20 * 86400;
			$this->einstellungen['komplettsicherung/aufbewahren_tage'] = 1;
			$this->neuerProzess();
			$this->datei('alice/files/b/c.bin', random_bytes(300000));
			$this->datei('bob/files/f.txt', 'neu');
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
			self::assertTrue($e['vollstaendig'], $was . ' ' . $n);
			// Es ging wirklich weiter und nicht über das Netz „es fehlt etwas, alles noch einmal lesen“
			self::assertFalse($e['voll'], $was . ' ' . $n);
			self::assertSame(0, $e['pruefung_fehler'], $was . ' ' . $n);
			$this->neuerProzess();
			self::assertCount(2, $this->dienst(Staende::class)->namen(), $was . ' ' . $n);
			$i = $this->inhalt($e['stand']);
			foreach (['alice/files/a.txt', 'alice/files/b/c.bin', 'alice/files/b/d.bin', 'bob/files/e.txt', 'bob/files/f.txt'] as $p) {
				self::assertSame(file_get_contents($this->daten . '/' . $p), $i['daten/' . $p], $was . ' ' . $n);
			}
			self::assertCount(7, $this->inhalt($vorher['stand']), $was . ' ' . $n);
			self::assertSame([], glob($this->daten . '/appdata_octest/komplettsicherung/arbeit/{offen,fertig}*', GLOB_BRACE), $was . ' ' . $n);
			if (!$gestorben) {
				self::assertGreaterThan(20, $n);
				return;
			}
		}
	}

	/** Dateien ändern sich zwischen dem Durchgang und dem Nachsehen, und der Prozess stirbt danach: Die neuen Blöcke dürfen nicht als gesichert gelten. */
	public function testStirbtBeimNachsehenGeaenderterDateien(): void {
		$treffer = 0;
		$ab = 0;
		// Erster Durchgang ohne Tod, um die Stelle zu finden, an der das Nachsehen beginnt
		for ($n = 0; $n === 0 || ($ab > 0 && $n < $ab + 25); $n = $n === 0 ? $ab : $n + 1) {
			$this->tearDown();
			$this->setUp();
			$this->einrichten();
			$this->dateienAnlegen();
			$this->sichere();
			$this->jetzt += 3600;
			$this->neuerProzess();
			$this->datei('bob/files/f.txt', 'neu');
			$this->datei('bob/files/g.txt', 'neu');
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->neuerProzess();
			$melden = function () use (&$ab): void {
				$ab = $ab === 0 ? $this->dbAufrufe : $ab;
			};
			$this->setzen(Dateileser::class, new class($melden) extends Dateileser {
				/** @var array<string, int> */
				private array $mal = [];

				public function __construct(
					private \Closure $melden,
				) {
				}

				public function lesen(string $pfad, string $name, BlockSenke $senke, array &$fortschritt, \Closure $weiter): array {
					$this->mal[$name] = ($this->mal[$name] ?? 0) + 1;
					if ($this->mal[$name] === 2 && in_array($name, ['f.txt', 'g.txt'], true)) {
						file_put_contents($pfad, 'geändert ' . $name);
						($this->melden)();
					}
					$r = parent::lesen($pfad, $name, $senke, $fortschritt, $weiter);
					// Beim ersten Mal so tun, als hätte sich die Datei beim Lesen geändert
					return ['stabil' => $r['stabil'] && ($this->mal[$name] > 1 || !in_array($name, ['f.txt', 'g.txt'], true))] + $r;
				}
			});
			$this->dbTodBei = $n;
			try {
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			} catch (Tod) {
			}
			$this->neuerProzess();
			$treffer += ($this->dienst(Laufablage::class)->lesen($id)['zustand'] ?? '') === 'nachsehen' ? 1 : 0;
			$e = $this->zuEnde($id);
			self::assertFalse($e['voll'], 'Stelle ' . $n);
			self::assertSame(0, $e['pruefung_fehler']);
			$this->neuerProzess();
			self::assertSame(file_get_contents($this->daten . '/bob/files/f.txt'), $this->inhalt($e['stand'])['daten/bob/files/f.txt']);
		}
		self::assertGreaterThan(5, $treffer);
	}

	public function testZaehltAbstuerzeOhneFortschritt(): void {
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		for ($i = 0; $i < 6; $i++) {
			$this->neuerProzess();
			$this->ziel->todBei = $i < 5 ? 1 : 0;
			try {
				$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			} catch (Tod) {
			}
		}
		$this->neuerProzess();
		$lauf = $this->dienst(Laufablage::class)->lesen($id);
		self::assertSame('fehler', $lauf['zustand'] ?? null);
		self::assertSame('abstuerze', $lauf['fehler'] ?? null);
	}

	public function testEreignisse(): void {
		$this->einrichten();
		$this->ziel->fehler = ZielFehler::VERBINDUNG;
		$this->ziel->fehlerZahl = 10;
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$this->ziel->fehler = ZielFehler::GESPERRT;
		$this->ziel->fehlerZahl = 10;
		$this->jetzt += 3600;
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('fehler', $this->dienst(Laufablage::class)->lesen($id)['zustand'] ?? null);
		$this->dienst(AblageDienst::class)->vergessen();
		self::assertEquals([new Speicherfehler('verbindung', true), new Speicherfehler('gesperrt', false), new AblageVergessen()], $this->ereignisse);
	}

	public function testVoruebergehenderFehlerWartetUndGehtWeiter(): void {
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->ziel->fehler = ZielFehler::VERBINDUNG;
		$this->ziel->fehlerZahl = 10;
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		$lauf = $this->dienst(Laufablage::class)->offen();
		self::assertSame('verbindung', $lauf['fehler'] ?? null);
		self::assertGreaterThan($this->jetzt, $lauf['naechster'] ?? 0);
		self::assertFalse($this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null)));
		self::assertTrue($this->zuEnde($id)['vollstaendig']);
	}

	public function testDauerhafterFehlerBeendetSofort(): void {
		$this->einrichten();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->ziel->fehler = ZielFehler::ANMELDUNG;
		$this->ziel->fehlerZahl = 100;
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('anmeldung', $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null);
		self::assertNull($this->dienst(Laufablage::class)->offen());
	}

	public function testKleineZeitscheiben(): void {
		$this->einrichten();
		$this->dateienAnlegen();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		for ($i = 0; $i < 500 && $this->dienst(Laufablage::class)->offen() !== null; $i++) {
			$this->neuerProzess();
			$this->jetzt++;
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(0));
		}
		self::assertGreaterThan(8, $i);
		self::assertTrue($this->zuEnde($id)['vollstaendig']);
	}

	public function testAbbrechen(): void {
		$this->einrichten();
		$id = $this->dienst(Laufdienst::class)->sichern('occ');
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(0));
		self::assertTrue($this->dienst(Laufdienst::class)->abbrechen());
		$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
		self::assertSame('abgebrochen', $this->dienst(Laufablage::class)->lesen($id)['zustand'] ?? null);
		self::assertArrayNotHasKey('sperre.json', $this->ziel->dateien);
	}
}
