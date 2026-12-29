<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Quelle;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\Quelle\Dateileser;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Quelle\Ordnerliste;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Tests\Hilfe\RamBloecke;

/** Ordner und Dateien werden während der Sicherung gegen Verweise getauscht: Nichts von außerhalb darf in den Stand. */
final class VerweisTest extends Kerntest {
	/** @return array<string, list<string>> Code => Beispiele */
	private function hinweise(string $stand): array {
		return array_column($this->dienst(Staende::class)->lesen($stand)['hinweise'], 'beispiele', 'code');
	}

	/** Führt $tun nach dem ersten Block jeder Datei mit diesem Namen aus. */
	private function beimLesen(string $name, \Closure $tun): void {
		$this->setzen(Dateileser::class, new class($name, $tun) extends Dateileser {
			public function __construct(
				private string $name,
				private \Closure $tun,
			) {
			}

			public function lesen(string $pfad, string $name, BlockSenke $senke, array &$fortschritt, \Closure $weiter): array {
				return parent::lesen($pfad, $name, $senke, $fortschritt, function (int $n) use ($weiter, $name): bool {
					if ($name === $this->name) {
						($this->tun)();
					}
					return $weiter($n);
				});
			}
		});
	}

	private function tauschen(string $pfad, string $ziel): void {
		if (!is_link($pfad)) {
			rename($pfad, $pfad . '-weg');
			symlink($ziel, $pfad);
		}
	}

	public function testOrdnerWirdBeimLesenGetauscht(): void {
		$this->einrichten();
		$this->datei('boese/files/a/00gross.bin', random_bytes(9 * 1024 * 1024));
		$this->datei('boese/files/a/config.php', 'harmlos');
		file_put_contents($this->wurzel . '/config/config.php', 'GEHEIM');
		$this->beimLesen('00gross.bin', fn () => $this->tauschen($this->daten . '/boese/files/a', $this->wurzel . '/config'));
		$e = $this->sichere();
		self::assertFalse($e['vollstaendig']);
		$i = $this->inhalt($e['stand']);
		self::assertNotContains('GEHEIM', $i);
		self::assertArrayNotHasKey('daten/boese/files/a/config.php', $i);
		self::assertContains('daten/boese/files/a/config.php', $this->hinweise($e['stand'])['datei_unlesbar'] ?? []);
	}

	/** Erst unruhig, beim Nachlesen ein Verweis: Auch der erste Inhalt bleibt nicht im Stand. */
	public function testDateiWirdVorDemNachlesenGetauscht(): void {
		$this->einrichten();
		$this->datei('boese/files/x.txt', 'offen');
		file_put_contents($this->wurzel . '/geheim', 'GEHEIM');
		$this->beimLesen('x.txt', fn () => $this->tauschen($this->daten . '/boese/files/x.txt', $this->wurzel . '/geheim'));
		$e = $this->sichere();
		self::assertFalse($e['vollstaendig']);
		self::assertArrayNotHasKey('daten/boese/files/x.txt', $this->inhalt($e['stand']));
		self::assertContains('daten/boese/files/x.txt', $this->hinweise($e['stand'])['datei_unlesbar'] ?? []);
	}

	public function testOrdnerWirdVorDemAuflistenGetauscht(): void {
		$this->einrichten();
		$this->datei('boese/files/a/x.txt', 'x');
		mkdir($this->wurzel . '/fremd');
		file_put_contents($this->wurzel . '/fremd/geheimer Name.txt', 'GEHEIM');
		$ordner = $this->daten . '/boese/files/a';
		$this->setzen(Ordnerliste::class, new class($this->dienst(Nextcloudpfade::class), fn (string $pfad) => $pfad === $ordner && $this->tauschen($ordner, $this->wurzel . '/fremd')) extends Ordnerliste {
			public function __construct(
				Nextcloudpfade $pfade,
				private \Closure $vorher,
			) {
				parent::__construct($pfade);
			}

			public function namen(string $pfad): \Generator {
				($this->vorher)($pfad);
				yield from parent::namen($pfad);
			}
		});
		$e = $this->sichere();
		self::assertSame([], array_filter(array_keys($this->inhalt($e['stand'])), static fn (string $p): bool => str_contains($p, 'geheimer Name')));
		self::assertContains('daten/boese/files/a', $this->hinweise($e['stand'])['ordner_unlesbar'] ?? []);
	}

	/** Ein zweiter Prozess tauscht Datei und Ordner so schnell er kann. */
	public function testEchtesRennen(): void {
		$o = $this->wurzel . '/rennen';
		mkdir($o . '/a', 0700, true);
		mkdir($o . '/fremd');
		file_put_contents($o . '/geheim', 'GEHEIM');
		file_put_contents($o . '/fremd/y', 'GEHEIM');
		file_put_contents($o . '/a/x', 'offen!');
		file_put_contents($o . '/a/y', 'offen!');
		$h = proc_open([PHP_BINARY, '-r', '$o = $argv[1]; $e = microtime(true) + 30;
			while (microtime(true) < $e) {
				@symlink("$o/geheim", "$o/l"); @rename("$o/l", "$o/a/x"); @file_put_contents("$o/n", "offen!"); @rename("$o/n", "$o/a/x");
				@rename("$o/a", "$o/b"); @symlink("$o/fremd", "$o/a"); @unlink("$o/a"); @rename("$o/b", "$o/a");
			}', $o], [], $rohre);
		self::assertIsResource($h);
		$leser = new Dateileser();
		$zahl = ['fertig' => 0, 'weg' => 0, 'unlesbar' => 0];
		try {
			$ende = microtime(true) + 3;
			while (microtime(true) < $ende) {
				foreach (['x', 'y'] as $n) {
					$b = new RamBloecke();
					$f = [];
					$r = $leser->lesen($o . '/a/' . $n, $n, $b, $f, static fn (): bool => true);
					self::assertNotContains('GEHEIM', $b->bloecke);
					$zahl[$r['ergebnis']]++;
				}
			}
		} finally {
			proc_terminate($h, 9);
			proc_close($h);
		}
		self::assertGreaterThan(50, $zahl['fertig'], json_encode($zahl, JSON_THROW_ON_ERROR));
		self::assertGreaterThan(50, $zahl['weg'] + $zahl['unlesbar'], json_encode($zahl, JSON_THROW_ON_ERROR));
	}

	/** Eine Datei, die beim Lesen durch eine neue ersetzt wird, ist kein Angriff. */
	public function testErsetzenBeimLesenBleibtErlaubt(): void {
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'alt');
		$einmal = false;
		$this->beimLesen('a.txt', function () use (&$einmal): void {
			if (!$einmal) {
				$einmal = true;
				file_put_contents($this->wurzel . '/neu', 'neu');
				rename($this->wurzel . '/neu', $this->daten . '/alice/files/a.txt');
			}
		});
		$e = $this->sichere();
		self::assertTrue($e['vollstaendig']);
		self::assertSame('neu', $this->inhalt($e['stand'])['daten/alice/files/a.txt']);
	}
}
