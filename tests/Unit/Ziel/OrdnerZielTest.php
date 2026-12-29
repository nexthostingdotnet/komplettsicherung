<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\Fehlertexte;
use OCA\Komplettsicherung\Ziel\Ordnerpruefung;
use OCA\Komplettsicherung\Ziel\OrdnerZiel;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielpruefung;
use OCP\IConfig;

/** Ordner als Ziel, seine Prüfung und die Probe eines Ziels, alles mit einem echten Ordner. */
class OrdnerZielTest extends ZielTestfall {
	private string $ordner = '';

	protected function setUp(): void {
		$this->ordner = (string)realpath(sys_get_temp_dir()) . '/ks-' . bin2hex(random_bytes(6));
		mkdir($this->ordner . '/ziel', 0700, true);
	}

	protected function tearDown(): void {
		$baum = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->ordner, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		/** @var \SplFileInfo $datei */
		foreach ($baum as $datei) {
			$datei->isDir() && !$datei->isLink() ? rmdir($datei->getPathname()) : unlink($datei->getPathname());
		}
		rmdir($this->ordner);
	}

	private function ziel(): OrdnerZiel {
		return new OrdnerZiel($this->l(), $this->ordner . '/ziel');
	}

	public function testRundlauf(): void {
		$ziel = $this->ziel();
		$ziel->schreiben('packs/ab/x', 'abcdefgh');
		$ziel->schreiben('packs/ab/x', '01234567');
		$ziel->schreiben('config', '');
		self::assertSame('01234567', $ziel->lesen('packs/ab/x'));
		self::assertSame('234', $ziel->lesenTeil('packs/ab/x', 2, 3));
		$this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->lesenTeil('packs/ab/x', 6, 3));
		self::assertSame(8, $ziel->groesse('packs/ab/x'));
		self::assertNull($ziel->groesse('packs/fehlt'));
		self::assertSame('0600', substr(sprintf('%o', fileperms($this->ordner . '/ziel/config')), -4));
		$liste = iterator_to_array($ziel->auflisten(''));
		ksort($liste);
		self::assertSame(['config' => 0, 'packs/ab/x' => 8], $liste);
		self::assertSame([], iterator_to_array($ziel->auflisten('gibtsnicht')));
		$ziel->loeschen('config');
		$ziel->loeschen('config');
		$this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->lesen('config'));
	}

	public function testVerknuepfungenUndResteErscheinenNicht(): void {
		symlink('/etc', $this->ordner . '/ziel/fremd');
		symlink('/etc/hostname', $this->ordner . '/ziel/fremd2');
		file_put_contents($this->ordner . '/ziel/a.00000000.teil', 'x');
		file_put_contents($this->ordner . '/ziel/b.00000000.teil', 'x');
		touch($this->ordner . '/ziel/a.00000000.teil', time() - 100000);
		self::assertSame([], iterator_to_array($this->ziel()->auflisten('')));
		self::assertSame(1, $this->ziel()->resteLoeschen());
		self::assertFileExists($this->ordner . '/ziel/b.00000000.teil');
	}

	/** Nextcloud setzt einen Fehlerhandler, der error_get_last() leer lässt. */
	public function testGrundBleibtAuchMitFremdemFehlerhandlerErkennbar(): void {
		set_error_handler(static fn (): bool => true);
		try {
			$ziel = $this->ziel();
			$e = $this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->lesenTeil('fehlt', 0, 5));
			self::assertSame('No such file or directory', $e->serverText());
		} finally {
			restore_error_handler();
		}
	}

	public function testFehlendeWurzelWirdNieAngelegt(): void {
		rmdir($this->ordner . '/ziel');
		$ziel = $this->ziel();
		$this->erwarte(ZielFehler::FEHLT, static fn () => $ziel->schreiben('a/b', 'x'));
		$this->erwarte(ZielFehler::FEHLT, static fn () => iterator_to_array($ziel->auflisten('')));
		self::assertDirectoryDoesNotExist($this->ordner . '/ziel');
	}

	public function testErlaubteOrdner(): void {
		mkdir($this->ordner . '/nc/data', 0700, true);
		mkdir($this->ordner . '/apps');
		symlink($this->ordner . '/nc/data', $this->ordner . '/umweg');
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn($this->ordner . '/nc/data');
		$config->method('getSystemValue')->willReturn([['path' => $this->ordner . '/apps', 'url' => '/apps', 'writable' => true]]);
		$pruefung = new Ordnerpruefung($config, $this->l());
		self::assertSame($this->ordner . '/ziel', $pruefung->pruefen($this->ordner . '/ziel/'));
		self::assertTrue($pruefung->gleichePlatte($this->ordner . '/ziel'));
		foreach (['relativ', '', $this->ordner . '/nc/data', $this->ordner . '/nc', $this->ordner . '/umweg', $this->ordner . '/apps', $this->ordner . '/fehlt', '/', '/proc', '/etc'] as $pfad) {
			$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $pruefung->pruefen($pfad));
		}
	}

	public function testProbeHinterlaesstNichts(): void {
		$ergebnis = (new Zielpruefung($this->l(), new Fehlertexte($this->l())))->pruefen($this->ziel());
		self::assertTrue($ergebnis['gut']);
		self::assertSame(['schreiben', 'auflisten', 'lesen', 'teil', 'ersetzen', 'loeschen', 'aufraeumen'], array_column($ergebnis['schritte'], 'schritt'));
		self::assertSame(['gut'], array_values(array_unique(array_column($ergebnis['schritte'], 'ergebnis'))));
		self::assertSame([], iterator_to_array($this->ziel()->auflisten('')));
	}

	public function testProbeNenntDenGrundUndRaeumtTrotzdemAuf(): void {
		$ziel = $this->createMock(Speicherziel::class);
		$name = '';
		$ziel->method('schreiben')->willReturnCallback(static function (string $n) use (&$name): void {
			$name = $n;
		});
		$ziel->method('groesse')->willReturn(2097152);
		$ziel->method('auflisten')->willReturnCallback(static function () use (&$name): \Generator {
			yield $name => 2097152;
		});
		$ziel->method('lesen')->willThrowException(new ZielFehler(ZielFehler::RECHTE, 'HTTP 403'));
		$ziel->expects(self::once())->method('loeschen')->willReturnCallback(static function (string $n) use (&$name): void {
			self::assertSame($name, $n);
		});
		$ziel->expects(self::once())->method('schliessen');
		$ergebnis = (new Zielpruefung($this->l(), new Fehlertexte($this->l())))->pruefen($ziel);
		self::assertFalse($ergebnis['gut']);
		self::assertSame(['gut', 'gut', 'fehler', 'ausgelassen', 'ausgelassen', 'ausgelassen', 'gut'], array_column($ergebnis['schritte'], 'ergebnis'));
		self::assertSame([ZielFehler::RECHTE, 'HTTP 403'], [$ergebnis['schritte'][2]['code'], $ergebnis['schritte'][2]['server']]);
		self::assertNotSame('', $ergebnis['schritte'][2]['text']);
	}
}
