<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\CurlFehler;
use OCA\Komplettsicherung\Ziel\SftpZiel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\TimeoutException;
use phpseclib3\Exception\UnableToConnectException;
use phpseclib3\Net\SFTP;

final class SftpZielTest extends ZielTestfall {
	public function testStummerServerHaeltNurKurzAuf(): void {
		$ziel = (new \ReflectionClass(SftpZiel::class))->newInstanceWithoutConstructor();
		foreach (['l' => $this->l(), 'adresse' => $this->adresse(), 'server' => 'ssh.example.com', 'port' => 22, 'eigenesNetz' => false] as $name => $wert) {
			(new \ReflectionProperty(SftpZiel::class, $name))->setValue($ziel, $wert);
		}
		$sftp = (new \ReflectionMethod(SftpZiel::class, 'aufbauen'))->invoke($ziel);
		self::assertInstanceOf(SFTP::class, $sftp);
		self::assertLessThanOrEqual(CurlFehler::VERBINDEN, $sftp->getTimeout());
	}

	/** Der Admin erfährt, ob der Server schweigt oder ablehnt, aber nicht, was hinter einem fremden Port antwortet. */
	public function testNetzfehlerVerraetNichtsUeberFremdePorts(): void {
		$ziel = (new \ReflectionClass(SftpZiel::class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(SftpZiel::class, 'l'))->setValue($ziel, $this->l());
		$netzfehler = new \ReflectionMethod(SftpZiel::class, 'netzfehler');
		$text = static fn (\Throwable $e): array => [($f = $netzfehler->invoke($ziel, $e)) instanceof ZielFehler ? $f->getMessage() : '', $f->serverText()];
		$zeit = $text(new TimeoutException('Timed out waiting for server'));
		self::assertSame($zeit, $text(new UnableToConnectException('Cannot connect to 10.0.0.5:22. Error 110. Connection timed out')));
		$nein = $text(new UnableToConnectException('Cannot connect to 10.0.0.5:22. Error 111. Connection refused'));
		self::assertNotSame($zeit[1], $nein[1]);
		foreach ([$zeit, $nein, $text(new ConnectionClosedException('220 mail.intern ESMTP Postfix'))] as [$code, $satz]) {
			self::assertSame(ZielFehler::VERBINDUNG, $code);
			self::assertStringEndsWith('.', $satz);
			self::assertDoesNotMatchRegularExpression('/Error|10\.0|Postfix|waiting/', $satz);
		}
	}
}
