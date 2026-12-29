<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Quelle;

use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Quelle\Ordnerliste;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

final class GangTest extends Kerntest {
	/** @return array<string, int> Code => Zahl */
	private function hinweise(string $stand): array {
		$aus = [];
		foreach ($this->dienst(Staende::class)->lesen($stand)['hinweise'] as $h) {
			$aus[$h['code']] = $h['zahl'];
		}
		return $aus;
	}

	public function testLueckenStehenImStand(): void {
		$this->einrichten();
		$this->datei('alice/files/gut.txt', 'gut');
		$this->datei('alice/files/gesperrt.txt', 'x');
		chmod($this->daten . '/alice/files/gesperrt.txt', 0);
		$this->datei('alice/files/zu/drin.txt', 'x');
		chmod($this->daten . '/alice/files/zu', 0);
		symlink('/etc', $this->daten . '/alice/files/verweis');
		posix_mkfifo($this->daten . '/alice/files/rohr', 0600);
		$this->datei('appdata_octest/preview/1.jpg', 'x');
		$e = $this->sichere();
		self::assertFalse($e['vollstaendig']);
		$h = $this->hinweise($e['stand']);
		self::assertSame(1, $h['datei_unlesbar'] ?? 0);
		self::assertSame(1, $h['ordner_unlesbar'] ?? 0);
		self::assertSame(1, $h['verweis'] ?? 0);
		self::assertSame(1, $h['sonderdatei'] ?? 0);
		self::assertSame(1, $h['ausgeschlossen_vorschau'] ?? 0);
		self::assertSame(1, $h['ausgeschlossen_arbeitsordner'] ?? 0);
		$i = $this->inhalt($e['stand']);
		self::assertArrayHasKey('daten/alice/files/gut.txt', $i);
		self::assertSame([], array_filter(array_keys($i), static fn (string $p): bool => str_contains($p, 'verweis/') || str_contains($p, 'preview')));
	}

	/** Was ausgelassen wurde, steht mit Namen im Stand; Ordner von Nutzern mit ähnlichen Namen sind keine Ausnahme. */
	public function testAuslassungenWerdenGenannt(): void {
		$this->einrichten();
		$nutzer = ['anna.log', 'team.log.1', 'updater-anna', 'komplettsicherung-test', 'komplettsicherung-vorher-x'];
		foreach ($nutzer as $n) {
			$this->datei($n . '/files/a.txt', $n);
		}
		$this->datei('nextcloud.log', 'x');
		$this->datei('alt.log.2', 'x');
		$this->datei('updater-octest/backups/a', 'x');
		$e = $this->sichere();
		$i = $this->inhalt($e['stand']);
		foreach ($nutzer as $n) {
			self::assertSame($n, $i['daten/' . $n . '/files/a.txt'] ?? null);
		}
		$b = array_column($this->dienst(Staende::class)->lesen($e['stand'])['hinweise'], 'beispiele', 'code');
		self::assertSame(['daten/alt.log.2', 'daten/nextcloud.log'], $b['ausgeschlossen_log'] ?? null);
		self::assertSame(['daten/updater-octest'], $b['ausgeschlossen_updater'] ?? null);
	}

	public function testDateiDieSichBeimLesenAendertWirdNachgelesen(): void {
		$this->einrichten();
		$this->datei('alice/files/a/lebt.bin', random_bytes(5 * 1024 * 1024));
		$pfad = $this->daten . '/alice/files/a/lebt.bin';
		$ziel = $this->ziel;
		$zahl = 0;
		$this->setzen(\OCA\Komplettsicherung\Quelle\Dateileser::class, new class($pfad, $zahl) extends \OCA\Komplettsicherung\Quelle\Dateileser {
			public function __construct(
				private string $pfad,
				private int $zahl,
			) {
			}

			public function lesen(string $pfad, string $name, \OCA\Komplettsicherung\Ablage\BlockSenke $senke, array &$fortschritt, \Closure $weiter): array {
				return parent::lesen($pfad, $name, $senke, $fortschritt, function (int $n) use ($weiter, $pfad): bool {
					if ($pfad === $this->pfad && $this->zahl++ < 1) {
						file_put_contents($pfad, 'neuer Inhalt', FILE_APPEND);
					}
					return $weiter($n);
				});
			}
		});
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertSame(file_get_contents($pfad), $this->inhalt($e['stand'])['daten/alice/files/a/lebt.bin']);
		self::assertArrayNotHasKey('datei_unruhig', $this->hinweise($e['stand']));
		self::assertSame($ziel, $this->ziel);
	}

	/**
	 * Führt $tun aus, sobald die genannte Datei zum n-ten Mal gelesen wird.
	 *
	 * @param array<string, \Closure(): void> $tun Teil des Pfads => Handlung, jede nur einmal
	 */
	private function beimLesen(array $tun): void {
		$this->setzen(\OCA\Komplettsicherung\Quelle\Dateileser::class, new class($tun) extends \OCA\Komplettsicherung\Quelle\Dateileser {
			public function __construct(
				private array $tun,
			) {
			}

			public function lesen(string $pfad, string $name, \OCA\Komplettsicherung\Ablage\BlockSenke $senke, array &$fortschritt, \Closure $weiter): array {
				foreach ($this->tun as $teil => $t) {
					if (str_contains($pfad, $teil)) {
						unset($this->tun[$teil]);
						$t();
					}
				}
				return parent::lesen($pfad, $name, $senke, $fortschritt, $weiter);
			}
		});
	}

	public function testVerschobenesFehltNicht(): void {
		$this->einrichten();
		$f = $this->daten . '/alice/files';
		$alt = time() - 100000;
		foreach (['a/1.txt', 'a/unter/2.txt', 'm.txt', 'n.txt', 'z/datei.txt', 'z/ordner/drin.txt', 'z/ordner/tief/unten.txt', 'z/ordner/tief/1', 'z/tausch/gleich.txt', 'b/tausch/gleich.txt'] as $p) {
			$this->datei('alice/files/' . $p, 'Inhalt von ' . $p, $alt);
		}
		$this->datei('boris/files/x.txt', 'x');
		foreach (['z/ordner/tief', 'z/ordner', 'z/tausch', 'z', 'a/unter', 'a', 'b/tausch', 'b', '.'] as $o) {
			touch($f . '/' . $o, $alt);
		}
		$this->beimLesen([
			'files/m.txt' => static function () use ($f): void {
				rename($f . '/z/datei.txt', $f . '/a/datei.txt');
				rename($f . '/z/ordner', $f . '/a/unter/ordner');
				// Gleicher Name, anderer Ordner: b/tausch ist schon gesichert, jetzt liegt dort der aus z
				rename($f . '/b/tausch', $f . '/b/vorher');
				rename($f . '/z/tausch', $f . '/b/tausch');
			},
		]);
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		$i = $this->inhalt($e['stand']);
		foreach (['a/datei.txt' => 'z/datei.txt', 'a/unter/ordner/drin.txt' => 'z/ordner/drin.txt', 'a/unter/ordner/tief/unten.txt' => 'z/ordner/tief/unten.txt', 'a/unter/ordner/tief/1' => 'z/ordner/tief/1',
			'b/tausch/gleich.txt' => 'z/tausch/gleich.txt', 'b/vorher/gleich.txt' => 'b/tausch/gleich.txt', 'a/1.txt' => 'a/1.txt'] as $hier => $von) {
			self::assertSame('Inhalt von ' . $von, $i['daten/alice/files/' . $hier] ?? null, $hier);
		}
		$stand = $this->dienst(Staende::class)->lesen($e['stand']);
		self::assertContains('alice', $stand['abgleichen']);
		self::assertSame(count(array_filter(array_keys($i), static fn (string $k): bool => str_starts_with($k, 'daten/'))), $stand['wurzeln']['daten']['zahl']);

		// Der nächste Lauf findet alles unverändert vor
		$this->jetzt += 86400;
		$this->neuerProzess();
		$zweiter = $this->sichere();
		self::assertSame(array_diff_key($i, ['daten/alice/files/z/datei.txt' => 1]), $this->inhalt($zweiter['stand']));
	}

	public function testAuchBeimNachlesenVerschobenes(): void {
		$this->einrichten();
		$f = $this->daten . '/alice/files';
		foreach (['a/1.txt', 'b/2.txt', 'm.txt', 'y/eins.txt', 'z/zwei.txt'] as $p) {
			$this->datei('alice/files/' . $p, 'Inhalt von ' . $p, time() - 100000);
		}
		$this->beimLesen([
			'files/m.txt' => static fn () => rename($f . '/y/eins.txt', $f . '/a/eins.txt'),
			// Während „eins“ nachgelesen wird, wandert „zwei“, das schon gesichert ist, und eine neue Datei kommt dazu
			'a/eins.txt' => static function () use ($f): void {
				rename($f . '/z/zwei.txt', $f . '/a/zwei.txt');
				file_put_contents($f . '/a/drei.txt', 'drei');
			},
		]);
		$i = $this->inhalt($this->sichere()['stand']);
		self::assertSame('Inhalt von y/eins.txt', $i['daten/alice/files/a/eins.txt'] ?? null);
		self::assertSame('Inhalt von z/zwei.txt', $i['daten/alice/files/a/zwei.txt'] ?? null);
		self::assertSame('Inhalt von z/zwei.txt', $i['daten/alice/files/z/zwei.txt'] ?? null, 'Die Datenbank kennt den alten Ort');
		self::assertSame('drei', $i['daten/alice/files/a/drei.txt'] ?? null);
	}

	public function testBewegungOhneEndeWirdGenannt(): void {
		$this->einrichten();
		$f = $this->daten . '/alice/files';
		$this->datei('alice/files/a/0.txt', '0');
		$this->datei('alice/files/m.txt', 'm');
		$tun = ['files/m.txt' => static fn () => file_put_contents($f . '/a/neu1-', 'x')];
		for ($n = 1; $n < 12; $n++) {
			$tun['a/neu' . $n . '-'] = static fn () => file_put_contents($f . '/a/neu' . ($n + 1) . '-', 'x');
		}
		$this->beimLesen($tun);
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertSame(1, $this->hinweise($e['stand'])['bewegung'] ?? 0);
	}

	public function testOhneKennungImDatenverzeichnisKeineSicherung(): void {
		$this->einrichten();
		unlink($this->daten . '/.ncdata');
		$this->expectExceptionMessage(LaufFehler::DATENVERZEICHNIS);
		$this->dienst(Laufdienst::class)->sichern('occ');
	}

	public function testObjektspeicherUndOracleWerdenAbgelehnt(): void {
		foreach ([['objectstore', ['class' => 'S3'], 'objektspeicher'], ['objectstore_multibucket', ['class' => 'S3'], 'objektspeicher'], ['dbtype', 'oci', 'oracle']] as [$k, $v, $fehler]) {
			$this->tearDown();
			$this->setUp();
			$this->einrichten();
			$this->system[$k] = $v;
			$id = $this->dienst(Laufdienst::class)->sichern('occ');
			$this->dienst(Laufdienst::class)->weiter(new Zeitbudget(null));
			self::assertSame($fehler, $this->dienst(Laufablage::class)->lesen($id)['fehler'] ?? null);
			self::assertSame([], $this->ziel->namen('staende'));
		}
	}

	public function testSqliteDateiWirdNieGelesen(): void {
		$this->einrichten();
		$this->datei('owncloud.db', 'x');
		$this->datei('owncloud.db-wal', 'x');
		$this->datei('owncloud.db-shm', 'x');
		$this->datei('alice/files/a.txt', 'x');
		foreach (['sqlite', 'sqlite3'] as $art) {
			$this->system['dbtype'] = $art;
			$this->jetzt += 60;
			$this->neuerProzess();
			$e = $this->sichere();
			self::assertSame(3, $this->hinweise($e['stand'])['ausgeschlossen_datenbankdatei'] ?? 0, $art);
			self::assertSame([], array_filter(array_keys($this->inhalt($e['stand'])), static fn (string $p): bool => str_contains($p, 'owncloud.db')));
		}
	}

	public function testOhneBestaetigtenNotfallschluesselKeineSicherung(): void {
		$this->dienst(\OCA\Komplettsicherung\Ablage\AblageDienst::class)->anlegen();
		$this->expectExceptionMessage(LaufFehler::NICHT_BESTAETIGT);
		$this->dienst(Laufdienst::class)->sichern('occ');
	}

	public function testOrdnerlisteSortiertAuchAusgelagert(): void {
		$o = $this->wurzel . '/viele';
		mkdir($o);
		$namen = [];
		for ($i = 0; $i < 1003; $i++) {
			$n = random_int(0, 1) === 1 ? (string)$i : "Zeile\n" . $i;
			touch($o . '/' . $n);
			$namen[] = $n;
		}
		sort($namen, SORT_STRING);
		$p = $this->dienst(Nextcloudpfade::class);
		foreach ([10, 100, 1003, 5000] as $je) {
			self::assertSame($namen, iterator_to_array((new Ordnerliste($p, $je))->namen($o), false));
		}
		self::assertSame([], glob($p->arbeitsordner() . '/namen-*'));
	}
}
