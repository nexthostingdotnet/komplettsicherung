<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Ablage\Ablage;
use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCA\Komplettsicherung\Rueckholung\Dateien\Dateischreiber;
use OCA\Komplettsicherung\Tests\Hilfe\RamZiel;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class DateischreiberTest extends TestCase {
	/** @var list<string> */
	private array $schritte = [];
	private bool $offen = false;

	private function schreiber(?Ablage $ablage = null): Dateischreiber {
		$db = $this->createStub(IDBConnection::class);
		$db->method('inTransaction')->willReturnCallback(fn (): bool => $this->offen);
		foreach (['beginTransaction' => true, 'commit' => false, 'rollBack' => false] as $was => $offen) {
			$db->method($was)->willReturnCallback(function () use ($was, $offen): void {
				$this->schritte[] = $was;
				$this->offen = $offen;
			});
		}
		$zugang = $this->createStub(AblageZugang::class);
		if ($ablage !== null) {
			$zugang->method('ablage')->willReturn($ablage);
		}
		return new Dateischreiber($db, $zugang);
	}

	private function heim(\Closure $neu): Folder {
		$speicher = $this->createStub(IStorage::class);
		$speicher->method('unlink')->willReturnCallback(function (string $p): bool {
			$this->schritte[] = 'unlink ' . $p;
			return true;
		});
		$heim = $this->createStub(Folder::class);
		$heim->method('newFile')->willReturnCallback($neu);
		$heim->method('nodeExists')->willReturn(false);
		$heim->method('getInternalPath')->willReturn('files');
		$heim->method('getStorage')->willReturn($speicher);
		return $heim;
	}

	public function testAllesInEinerTransaktion(): void {
		$heim = $this->heim(function (string $p, string $inhalt): File {
			$this->schritte[] = $p . ' ' . $inhalt;
			$f = $this->createStub(File::class);
			$f->method('getSize')->willReturn(strlen($inhalt));
			$f->method('touch')->willReturnCallback(function (int $t): void {
				$this->schritte[] = 'touch ' . $t;
			});
			return $f;
		});
		self::assertTrue($this->schreiber()->anlegen($heim, 'o/a.txt', 'abc', 1000));
		self::assertSame(['beginTransaction', 'o/a.txt abc', 'touch 1000', 'commit'], $this->schritte);
	}

	public function testMisslingtOhneSpuren(): void {
		$heim = $this->heim(static fn () => throw new NotPermittedException());
		self::assertFalse($this->schreiber()->anlegen($heim, 'o/a.txt', 'abc', 1000));
		self::assertSame(['beginTransaction', 'rollBack', 'unlink files/o/a.txt'], $this->schritte);
	}

	public function testGleicherInhaltWirdErkannt(): void {
		$ablage = new Ablage('x', new RamZiel(), Hauptschluessel::erzeugen());
		$inhalt = str_repeat('a', BlockSenke::HOECHSTENS) . 'Ende';
		$ids = [$ablage->krypto->id('d', substr($inhalt, 0, BlockSenke::HOECHSTENS)), $ablage->krypto->id('d', 'Ende')];
		$datei = function (string $da): File {
			$f = $this->createStub(File::class);
			$f->method('getSize')->willReturn(strlen($da));
			$speicher = $this->createStub(IStorage::class);
			$f->method('getStorage')->willReturn($speicher);
			$f->method('getInternalPath')->willReturn('files/a.txt');
			$speicher->method('fopen')->willReturnCallback(static function () use ($da) {
				$h = fopen('php://temp', 'w+b');
				fwrite($h, $da);
				rewind($h);
				return $h;
			});
			return $f;
		};
		$s = $this->schreiber($ablage);
		self::assertTrue($s->gleich($datei($inhalt), strlen($inhalt), $ids));
		self::assertTrue($s->gleich($datei(''), 0, []));
		self::assertFalse($s->gleich($datei(substr($inhalt, 0, -1) . 'x'), strlen($inhalt), $ids));
		self::assertFalse($s->gleich($datei($inhalt), strlen($inhalt), [$ids[0]]));
		self::assertFalse($s->gleich($datei('kurz'), strlen($inhalt), $ids));
	}
}
