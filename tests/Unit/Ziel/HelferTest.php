<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\FtpListe;
use OCA\Komplettsicherung\Ziel\HostSchluessel;
use OCA\Komplettsicherung\Ziel\Servertext;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielname;

/** Kleine Helfer der Speicherziele. */
class HelferTest extends ZielTestfall {
	public function testMlsd(): void {
		self::assertSame(['name' => 'a b', 'ordner' => false, 'groesse' => 12, 'zeit' => 1577836800], FtpListe::mlsd('Type=file;Size=12;Modify=20200101000000.123; a b'));
		self::assertTrue(FtpListe::mlsd('modify=20200101000000;type=dir;unix.mode=0755; packs')['ordner'] ?? false);
		self::assertNull(FtpListe::mlsd('type=cdir;modify=20200101000000; .'));
		self::assertNull(FtpListe::mlsd('type=OS.unix=symlink; x'));
		self::assertNull(FtpListe::mlsd(''));
	}

	public function testList(): void {
		self::assertSame(['name' => 'config', 'ordner' => false, 'groesse' => 17825792, 'zeit' => null], FtpListe::list('-rw-------    1 1001     1001     17825792 Dec 23 00:04 config'));
		self::assertSame('packs', FtpListe::list('drwxr-xr-x    2 ftp      ftp          4096 Dec 23  2025 packs')['name'] ?? '');
		self::assertSame(5, FtpListe::list('-rw-r--r-- 1 me group mit leer 5 23. Dez 00:04 x')['groesse'] ?? 0);
		self::assertNull(FtpListe::list('lrwxrwxrwx    1 0        0               7 Dec 23 00:04 x -> /etc'));
		self::assertNull(FtpListe::list('total 12'));
		self::assertSame(['name' => 'a.txt', 'ordner' => false, 'groesse' => 1234567, 'zeit' => null], FtpListe::list('12-23-26  10:04AM            1,234,567 a.txt'));
		self::assertTrue(FtpListe::list('12-23-2026  10:04       <DIR>          packs')['ordner'] ?? false);
	}

	public function testZielname(): void {
		Zielname::pruefen('packs/ab/0123.idx');
		self::assertMatchesRegularExpression('/^a\/b\.[0-9a-f]{8}\.teil$/', Zielname::zwischenname('a/b'));
		self::assertTrue(Zielname::istRest(Zielname::zwischenname('a')));
		self::assertSame('packs', Zielname::ordner('packs/'));
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => Zielname::ordner('../'));
	}

	public function testServertextOhneGeheimnisUndOhneSteuerzeichen(): void {
		self::assertSame('login *** *** failed', Servertext::saeubern("login ab+c\r\n" . rawurlencode('ab+c') . " <b>failed</b>\0", ['ab+c', '']));
		self::assertSame(301, mb_strlen(Servertext::saeubern(str_repeat('ä', 500))));
		self::assertSame('x?', str_replace("\u{FFFD}", '?', Servertext::saeubern("x\xff")));
		self::assertTrue(Servertext::klingtVoll('552 Disk full - please delete'));
		self::assertFalse(Servertext::klingtVoll('Permission denied'));
	}

	public function testHostSchluessel(): void {
		// Schlüssel und Fingerabdruck von github.com, wie GitHub sie veröffentlicht
		$text = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
		$schluessel = HostSchluessel::lesen($text);
		self::assertNotNull($schluessel);
		self::assertSame('SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU', $schluessel->fingerabdruck());
		self::assertSame($text, $schluessel->text());
		self::assertSame(['ssh-ed25519'], $schluessel->verfahren());
		$anderer = HostSchluessel::lesen('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJm');
		self::assertNotNull($anderer);
		self::assertFalse($schluessel->gleich($anderer));
		foreach (['', 'ssh-ed25519', 'ssh-ed25519 !!!', 'ssh-ed25519 AAAA', 'x ' . base64_encode("\0\0\0\x03abc")] as $kaputt) {
			self::assertNull(HostSchluessel::lesen($kaputt));
		}
	}
}
