<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\EingabeFehler;
use OCA\Komplettsicherung\Ziel\Eingabepruefung;
use OCA\Komplettsicherung\Ziel\FtpZiel;
use OCA\Komplettsicherung\Ziel\Ordnerpruefung;
use OCA\Komplettsicherung\Ziel\OrdnerZiel;
use OCA\Komplettsicherung\Ziel\S3Ziel;
use OCA\Komplettsicherung\Ziel\SftpZiel;
use OCA\Komplettsicherung\Ziel\SmbZiel;
use OCA\Komplettsicherung\Ziel\WebdavZiel;
use OCA\Komplettsicherung\Ziel\Zielarten;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Services\IAppConfig;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\Security\ICrypto;

/** Fabrik samt Eingabeprüfung: speichern, öffnen, Geheimnisse behalten und nie herausgeben. */
class ZielFabrikTest extends ZielTestfall {
	private const HOST = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
	private const S3 = ['endpunkt' => 's3.Example.com/', 'region' => 'eu-1', 'bucket' => 'eimer', 'ordner' => '/nc//sicherung/', 'schluessel_id' => 'KENNUNG', 'geheimer_schluessel' => 'streng-geheim'];
	private const SFTP = ['server' => 'ssh.example.com', 'port' => '2222', 'nutzer' => 'anna', 'passwort' => 'streng-geheim', 'ordner' => '/srv/nc', 'host_schluessel' => self::HOST];

	private string $gespeichert = '';
	private bool $entschluesselbar = true;

	private function fabrik(): ZielFabrik {
		$config = $this->createStub(IAppConfig::class);
		$config->method('getAppValueString')->willReturnCallback(fn (): string => $this->gespeichert);
		$config->method('setAppValueString')->willReturnCallback(function (string $_schluessel, string $wert, bool $lazy, bool $sensitive): bool {
			self::assertTrue($lazy && $sensitive);
			$this->gespeichert = $wert;
			return true;
		});
		$config->method('deleteAppValue')->willReturnCallback(function (): void {
			$this->gespeichert = '';
		});
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $text): string => strrev(base64_encode($text)));
		$crypto->method('decrypt')->willReturnCallback(fn (string $text): string => $this->entschluesselbar ? (string)base64_decode(strrev($text)) : throw new \RuntimeException('HMAC does not match.'));
		$ordner = new Ordnerpruefung($this->createStub(IConfig::class), $this->l());
		$arten = new Zielarten($this->l());
		return new ZielFabrik($config, $crypto, $this->http([]), $this->createStub(ICertificateManager::class),
			$arten, new Eingabepruefung($arten, $ordner, $this->l()), $ordner, $this->adresse(), $this->l());
	}

	/** @param array<string, mixed> $eingaben */
	private function feldfehler(string $art, array $eingaben): array {
		try {
			$this->fabrik()->entwurf($art, $eingaben);
		} catch (EingabeFehler $e) {
			self::assertSame(ZielFehler::EINSTELLUNG, $e->getMessage());
			return array_keys($e->felder());
		}
		return [];
	}

	public function testSpeichernBereinigtUndGibtGeheimnisseNieHeraus(): void {
		$fabrik = $this->fabrik();
		self::assertNull($fabrik->gespeichert());
		$fabrik->speichern(Zielarten::S3, self::S3);
		$stand = $fabrik->gespeichert();
		self::assertNotNull($stand);
		self::assertSame('https://s3.example.com', $stand['werte']['endpunkt']);
		self::assertSame('nc/sicherung', $stand['werte']['ordner']);
		self::assertTrue($stand['werte']['pfadstil']);
		self::assertSame(['geheimer_schluessel' => true], $stand['gesetzt']);
		self::assertStringNotContainsString('streng-geheim', serialize($stand));
		self::assertStringNotContainsString('streng-geheim', $this->gespeichert);
		self::assertInstanceOf(S3Ziel::class, $fabrik->oeffnen());
		$fabrik->vergessen();
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $fabrik->oeffnen());
	}

	public function testLeeresGeheimnisBleibtNurBeiGleichemServer(): void {
		$fabrik = $this->fabrik();
		$fabrik->speichern(Zielarten::SFTP, self::SFTP);
		$vorher = $this->gespeichert;
		$fabrik->speichern(Zielarten::SFTP, ['passwort' => '', 'ordner' => 'anders'] + self::SFTP);
		self::assertNotSame($vorher, $this->gespeichert);
		self::assertSame(['passwort' => true, 'privater_schluessel' => false, 'kennwort' => false], $fabrik->gespeichert()['gesetzt'] ?? []);
		$neuerSchluessel = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('x', 32));
		foreach (['server' => 'boese.example.com', 'port' => '22', 'nutzer' => 'x', 'host_schluessel' => $neuerSchluessel] as $feld => $wert) {
			$e = $this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $fabrik->entwurf(Zielarten::SFTP, [$feld => $wert, 'passwort' => ''] + self::SFTP));
			self::assertInstanceOf(EingabeFehler::class, $e);
			self::assertSame(['passwort'], array_keys($e->felder()));
		}
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $fabrik->entwurf(Zielarten::FTP, ['passwort' => '', 'server' => 'ssh.example.com', 'nutzer' => 'anna']));
	}

	public function testNichtMehrLesbareZugangsdaten(): void {
		$fabrik = $this->fabrik();
		$fabrik->speichern(Zielarten::S3, self::S3);
		$this->entschluesselbar = false;
		self::assertSame(['geheimer_schluessel' => false], $fabrik->gespeichert()['gesetzt'] ?? []);
		$e = $this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $fabrik->oeffnen());
		self::assertNull($e->getPrevious());
	}

	public function testJedeArtLaesstSichOeffnen(): void {
		$fabrik = $this->fabrik();
		$konto = ['server' => 'x.example.com', 'nutzer' => 'a', 'passwort' => 'p'];
		self::assertInstanceOf(WebdavZiel::class, $fabrik->entwurf(Zielarten::WEBDAV, ['adresse' => 'https://x.example.com/dav/', 'nutzer' => 'a', 'passwort' => 'p']));
		self::assertInstanceOf(SftpZiel::class, $fabrik->entwurf(Zielarten::SFTP, self::SFTP));
		self::assertInstanceOf(FtpZiel::class, $fabrik->entwurf(Zielarten::FTP, $konto));
		self::assertInstanceOf(SmbZiel::class, $fabrik->entwurf(Zielarten::SMB, $konto + ['freigabe' => 'sicherung']));
		self::assertInstanceOf(OrdnerZiel::class, $fabrik->entwurf(Zielarten::ORDNER, ['pfad' => sys_get_temp_dir()]));
		$this->erwarte(ZielFehler::EINSTELLUNG, static fn () => $fabrik->entwurf('band', []));
	}

	public function testFalscheEingabenWerdenJeFeldGemeldet(): void {
		self::assertSame(['endpunkt', 'bucket', 'schluessel_id', 'geheimer_schluessel'], $this->feldfehler(Zielarten::S3, []));
		self::assertSame(['endpunkt'], $this->feldfehler(Zielarten::S3, ['endpunkt' => 'http://s3.example.com'] + self::S3));
		self::assertSame([], $this->feldfehler(Zielarten::S3, ['endpunkt' => 'http://s3.example.com', 'ohne_tls' => true] + self::S3));
		foreach (['ftp://x', 'https://a:b@x.example.com', 'https://x.example.com/?a', 'https://', 'file:///etc', 'https://x/../y', "https://x\ny"] as $adresse) {
			self::assertSame(['endpunkt'], $this->feldfehler(Zielarten::S3, ['endpunkt' => $adresse] + self::S3), $adresse);
		}
		foreach (['../x', 'a/./b', "a\nb", 'a:b', 'a"b', 'a;b', ' /x '] as $ordner) {
			self::assertSame($ordner === ' /x ' ? [] : ['ordner'], $this->feldfehler(Zielarten::S3, ['ordner' => $ordner] + self::S3), $ordner);
		}
		self::assertSame(['port', 'host_schluessel'], $this->feldfehler(Zielarten::SFTP, ['port' => '70000', 'host_schluessel' => 'x'] + self::SFTP));
		self::assertSame(['server'], $this->feldfehler(Zielarten::SFTP, ['server' => 'ssh.example.com/x'] + self::SFTP));
		self::assertSame(['anmeldung'], $this->feldfehler(Zielarten::SFTP, ['anmeldung' => 'karte'] + self::SFTP));
		self::assertSame(['privater_schluessel'], $this->feldfehler(Zielarten::SFTP, ['anmeldung' => 'schluessel'] + self::SFTP));
		self::assertSame(['pfad'], $this->feldfehler(Zielarten::ORDNER, ['pfad' => '/gibt/es/nicht']));
	}

	public function testFtpOhneVerschluesselungNurMitBestaetigung(): void {
		$ftp = ['server' => 'x.example.com', 'nutzer' => 'a', 'passwort' => 'p', 'verschluesselung' => 'keine'];
		self::assertSame(['ohne_tls'], $this->feldfehler(Zielarten::FTP, $ftp));
		self::assertSame([], $this->feldfehler(Zielarten::FTP, $ftp + ['ohne_tls' => true]));
		self::assertSame(['ohne_tls'], array_column($this->fabrik()->hinweise(Zielarten::FTP, $ftp), 'code'));
	}

	/** Ein Zeilenumbruch in Passwort oder Nutzer wäre bei FTP und smbclient ein weiterer Befehl. */
	public function testKeineEingeschleustenBefehle(): void {
		$konto = ['server' => 'x.example.com', 'nutzer' => 'a', 'passwort' => 'p'];
		self::assertSame(['passwort'], $this->feldfehler(Zielarten::FTP, ['passwort' => "p\r\nDELE x"] + $konto));
		self::assertSame(['nutzer'], $this->feldfehler(Zielarten::FTP, ['nutzer' => "a\r\nDELE x"] + $konto));
		self::assertSame(['freigabe'], $this->feldfehler(Zielarten::SMB, ['freigabe' => '../x'] + $konto));
	}

	public function testFeldbeschreibungIstVollstaendig(): void {
		foreach ($this->fabrik()->arten() as $art) {
			$namen = array_column($art['felder'], 'name');
			self::assertSame($namen, array_values(array_unique($namen)));
			foreach (Zielarten::BINDUNG[$art['art']] as $feld) {
				self::assertContains($feld, $namen);
			}
			foreach ($art['felder'] as $feld) {
				self::assertNotSame('', $feld['titel']);
				if ($feld['nur_wenn'] !== null) {
					self::assertLessThan(array_search($feld['name'], $namen, true), array_search($feld['nur_wenn']['feld'], $namen, true));
				}
			}
		}
	}
}
