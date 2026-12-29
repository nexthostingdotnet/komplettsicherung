<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Rueckholung\Dateien\Dateischreiber;
use OCA\Komplettsicherung\Rueckholung\Dateien\Rueckhollauf;
use OCA\Komplettsicherung\Rueckholung\Dateien\Stoebern;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\Encryption\IManager as Verschluesselung;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/** Eine vorhandene Datei wird erst angefasst, wenn ihr neuer Inhalt vollständig und geprüft hier liegt. */
final class UeberschreibenTest extends Kerntest {
	private string $platte = 'alter Inhalt';
	private int $geholt = 0;

	/** @param \Closure(int): string $holen liefert je Aufruf (ab 1) einen Block */
	private function ueberschreiben(\Closure $holen, int $groesse, ?int $frei = null): Rueckhollauf {
		$quelle = $this->createStub(BlockQuelle::class);
		$quelle->method('holen')->willReturnCallback(function () use ($holen): string {
			return $holen(++$this->geholt);
		});
		$r = new class($frei, $this->dienst(Stoebern::class), new BaumLeser($quelle), $quelle, $this->dienst(AblageDienst::class), $this->createStub(IRootFolder::class), $this->createStub(IUserManager::class), $this->createStub(Verschluesselung::class), $this->dienst(Nextcloudpfade::class), $this->dienst(Luecken::class), $this->dienst(Dateischreiber::class), $this->dienst(Vermietung::class), $this->createStub(IFactory::class), $this->dienst(Konfig::class)) extends Rueckhollauf {
			public function __construct(
				private ?int $platz,
				mixed ...$teile,
			) {
				parent::__construct(...$teile);
			}

			protected function frei(string $ordner): ?int {
				return $this->platz ?? parent::frei($ordner);
			}
		};
		$ort = $this->createStub(IMountPoint::class);
		$ort->method('getMountPoint')->willReturn('/alice/');
		$datei = $this->createStub(File::class);
		$datei->method('getMountPoint')->willReturn($ort);
		$datei->method('getSize')->willReturnCallback(fn (): int => strlen($this->platte));
		$datei->method('putContent')->willReturnCallback(function (mixed $strom): void {
			// wie Nextcloud: erst leeren, dann füllen
			$this->platte = '';
			while (!feof($strom)) {
				$this->platte .= (string)fread($strom, 8192);
			}
		});
		$heim = $this->createStub(Folder::class);
		$heim->method('getMountPoint')->willReturn($ort);
		$heim->method('get')->willReturn($datei);
		(new \ReflectionMethod(Rueckhollauf::class, 'eintrag'))->invoke($r, 1, ['zaehler' => []], $heim, ['name' => 'a.txt', 'art' => 'datei', 'groesse' => $groesse, 'mtime' => 5, 'ctime' => 5,
			'inode' => 1, 'rechte' => 0644, 'bloecke' => ['a', 'b'], 'listen' => [], 'baum' => null, 'zahl' => 0, 'verweis' => null, 'unsicher' => false], 'a.txt');
		return $r;
	}

	protected function setUp(): void {
		parent::setUp();
		self::assertTrue($this->dienst(Vermietung::class)->nehmen());
	}

	/** @return list<string> */
	private function codes(): array {
		return array_column($this->dienst(Luecken::class)->hinweise(1), 'code');
	}

	protected function tearDown(): void {
		self::assertSame([], glob($this->dienst(Nextcloudpfade::class)->arbeitsordner() . '/holen-*'));
		parent::tearDown();
	}

	public function testErsetztUndHoltNurEinmal(): void {
		$gross = random_bytes(3 * 1024 * 1024);
		$this->ueberschreiben(static fn (int $n): string => $n === 1 ? $gross : 'Ende', strlen($gross) + 4);
		self::assertSame($gross . 'Ende', $this->platte);
		self::assertSame(2, $this->geholt);
		self::assertSame([], $this->codes());
	}

	public function testSpeicherFaelltMittendrinAus(): void {
		for ($ab = 1; $ab <= 4; $ab++) {
			$this->geholt = 0;
			$this->platte = 'alter Inhalt';
			try {
				$this->ueberschreiben(static fn (int $n): string => $n >= $ab ? throw new ZielFehler(ZielFehler::VERBINDUNG) : 'neu ' . $n, 10);
			} catch (ZielFehler) {
				self::assertSame('alter Inhalt', $this->platte, 'Ausfall beim Holen ' . $ab);
				continue;
			}
			self::assertSame('neu 1neu 2', $this->platte);
		}
	}

	public function testBeschaedigteBloecke(): void {
		$this->ueberschreiben(static fn (int $n): string => $n === 2 ? throw new AblageFehler(AblageFehler::BESCHAEDIGT, 'b') : 'neu', 6);
		self::assertSame('alter Inhalt', $this->platte);
		$this->ueberschreiben(static fn (int $n): string => 'x', 99);
		self::assertSame('alter Inhalt', $this->platte);
		self::assertSame(['holen_daten_beschaedigt'], $this->codes());
	}

	/** Ein vertippter Pfad heißt nicht, dass die Sicherung beschädigt ist */
	public function testUnbekannterPfad(): void {
		foreach ([[AblageFehler::BLOCK_FEHLT, Stoebern::PFAD, 'holen_nicht_im_stand'], [AblageFehler::BLOCK_FEHLT, str_repeat('a', 64), 'holen_daten_beschaedigt'], [AblageFehler::BESCHAEDIGT, 'b', 'holen_daten_beschaedigt']] as $i => [$code, $stelle, $soll]) {
			$s = $this->createStub(Stoebern::class);
			$s->method('finden')->willThrowException(new AblageFehler($code, $stelle));
			$r = new Rueckhollauf($s, $this->dienst(BaumLeser::class), $this->createStub(BlockQuelle::class), $this->dienst(AblageDienst::class), $this->createStub(IRootFolder::class), $this->createStub(IUserManager::class), $this->createStub(Verschluesselung::class), $this->dienst(Nextcloudpfade::class), $this->dienst(Luecken::class), $this->dienst(Dateischreiber::class), $this->dienst(Vermietung::class), $this->createStub(IFactory::class), $this->dienst(Konfig::class));
			$d = (new \ReflectionMethod($r, 'beginnen'))->invoke($r, 10 + $i, ['stand' => 's', 'nr' => 0], 'daten/alice/files/x', 'alice', $this->createStub(Folder::class));
			self::assertSame(1, $d['nr'], 'weiter mit dem nächsten');
			self::assertSame([$soll], array_column($this->dienst(Luecken::class)->hinweise(10 + $i), 'code'));
		}
	}

	/** Eine unbekannte ID heißt nicht, dass die Sicherung beschädigt ist */
	public function testUnbekannterStand(): void {
		$this->dienst(Vermietung::class)->freigeben();
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$stand = $this->sichere()['stand'];
		$r = $this->dienst(Rueckhollauf::class);
		$beginnen = fn (string $s): mixed => (new \ReflectionMethod($r, 'beginnen'))->invoke($r, 20, ['stand' => $s, 'nr' => 0], 'daten/alice/files/a.txt', 'alice', $this->createStub(Folder::class));
		try {
			$beginnen(substr($stand, 0, -1) . ($stand[-1] === 'a' ? 'b' : 'a'));
			self::fail('unbekannt');
		} catch (LaufFehler $e) {
			self::assertSame(LaufFehler::KEIN_STAND, $e->getMessage());
		}
		self::assertSame([], $this->dienst(Luecken::class)->hinweise(20));
	}

	/** Der Stand selbst meldet einen fehlenden Pfad anders als einen fehlenden Block */
	public function testStoebernNenntDenPfad(): void {
		$this->dienst(Vermietung::class)->freigeben();
		$this->einrichten();
		$this->datei('alice/files/a.txt', 'a');
		$stand = $this->sichere()['stand'];
		$stelle = function (string $pfad) use ($stand): string {
			try {
				$this->dienst(Stoebern::class)->finden($stand, $pfad);
				return 'da';
			} catch (AblageFehler $e) {
				return $e->stelle();
			}
		};
		self::assertSame(['da', Stoebern::PFAD, Stoebern::PFAD], array_map($stelle, ['daten/alice/files/a.txt', 'daten/alice/files/b.txt', 'daten/bob']));
	}

	public function testKeinPlatz(): void {
		$this->ueberschreiben(static fn (int $n): string => 'neu', 6, 1000);
		self::assertSame('alter Inhalt', $this->platte);
		self::assertSame(0, $this->geholt);
		self::assertSame(['holen_kein_platz'], $this->codes());
	}
}
