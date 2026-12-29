<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Welche Speicherarten es gibt und welche Felder sie brauchen. Daraus baut die Oberfläche ihre Formulare, und danach prüft
 * Eingabepruefung. Feldtypen: text, adresse, zahl, geheim, geheim_mehrzeilig, schalter, auswahl, host_schluessel.
 *
 * @psalm-type Feld = array{
 *     name: string,
 *     typ: string,
 *     titel: string,
 *     hinweis: string,
 *     pflicht: bool,
 *     vorgabe: string|int|bool,
 *     optionen: list<array{wert: string, titel: string}>,
 *     nur_wenn: array{feld: string, wert: string}|null
 * }
 * @psalm-type Art = array{art: string, titel: string, beschreibung: string, verfuegbar: bool, grund: string, felder: list<Feld>, bindung: list<string>}
 * @psalm-api
 */
final class Zielarten {
	public const S3 = 's3';
	public const WEBDAV = 'webdav';
	public const SFTP = 'sftp';
	public const FTP = 'ftp';
	public const SMB = 'smb';
	public const ORDNER = 'ordner';

	/**
	 * Felder, die bestimmen, wohin ein gespeichertes Passwort geht. Ändert sich eines, muss es neu eingegeben werden: Sonst
	 * ließe es sich mit einer anderen Adresse oder einem anderen Host-Schlüssel an einen fremden Server schicken.
	 */
	public const BINDUNG = [
		self::S3 => ['endpunkt', 'schluessel_id'],
		self::WEBDAV => ['adresse', 'nutzer'],
		self::SFTP => ['server', 'port', 'nutzer', 'anmeldung', 'host_schluessel'],
		self::FTP => ['server', 'port', 'nutzer', 'verschluesselung'],
		self::SMB => ['server', 'nutzer', 'arbeitsgruppe'],
		self::ORDNER => [],
	];

	private const ORDNERNAME = 'nextcloud-backup';

	public function __construct(
		private IL10N $l,
	) {
	}

	/** @return list<Art> */
	public function alle(): array {
		/** @var mixed $protokolle */
		$protokolle = (curl_version() ?: [])['protocols'] ?? [];
		$ftp = is_array($protokolle) && in_array('ftp', $protokolle, true);
		$smb = Smbclient::programm() !== null;
		return [
			$this->art(self::S3, $this->l->t('S3 storage'), $this->l->t('Object storage of any provider that supports the S3 protocol.'), $this->s3()),
			$this->art(self::WEBDAV, $this->l->t('WebDAV or another Nextcloud'), $this->l->t('A folder on another Nextcloud or any WebDAV server.'), $this->webdav()),
			$this->art(self::SFTP, $this->l->t('SFTP'), $this->l->t('A folder on a server you reach through SSH.'), $this->sftp()),
			$this->art(self::SMB, $this->l->t('Windows share (SMB)'), $this->l->t('A shared folder on a NAS or Windows server.'), $this->smb(), $smb ? '' : Smbclient::fehlt($this->l)),
			$this->art(self::FTP, $this->l->t('FTP or FTPS'), $this->l->t('For older storage without SFTP. Choose FTPS whenever the server offers it.'), $this->ftp(), $ftp ? '' : $this->l->t('PHP on this server was built without FTP support.')),
			$this->art(self::ORDNER, $this->l->t('Folder on this server'), $this->l->t('A second drive or a mounted network drive.'), $this->ordner()),
		];
	}

	/**
	 * @return list<Feld>
	 * @throws ZielFehler
	 */
	public function felder(string $art): array {
		return match ($art) {
			self::S3 => $this->s3(),
			self::WEBDAV => $this->webdav(),
			self::SFTP => $this->sftp(),
			self::FTP => $this->ftp(),
			self::SMB => $this->smb(),
			self::ORDNER => $this->ordner(),
			default => throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('Unknown kind of storage.')),
		};
	}

	/**
	 * @param list<Feld> $felder
	 * @return Art
	 */
	private function art(string $art, string $titel, string $beschreibung, array $felder, string $grund = ''): array {
		return ['art' => $art, 'titel' => $titel, 'beschreibung' => $beschreibung, 'verfuegbar' => $grund === '', 'grund' => $grund, 'felder' => $felder, 'bindung' => self::BINDUNG[$art] ?? []];
	}

	/** @return list<Feld> */
	private function s3(): array {
		return [
			$this->feld('endpunkt', 'adresse', $this->l->t('Server address'), $this->l->t('For example https://s3.example.com, without the bucket name.')),
			$this->feld('region', 'text', $this->l->t('Region'), $this->l->t('As stated by the provider. Many accept us-east-1.'), vorgabe: 'us-east-1'),
			$this->feld('bucket', 'text', $this->l->t('Bucket')),
			$this->ordnerfeld(),
			$this->feld('schluessel_id', 'text', $this->l->t('Access key ID')),
			$this->feld('geheimer_schluessel', 'geheim', $this->l->t('Secret access key')),
			$this->feld('pfadstil', 'schalter', $this->l->t('Bucket name in the path'), $this->l->t('Turn this off if the provider expects the bucket name in front of the server address.'), false, true),
			$this->eigenesNetz(),
			$this->ohneTls(),
		];
	}

	/** @return list<Feld> */
	private function webdav(): array {
		return [
			$this->feld('adresse', 'adresse', $this->l->t('WebDAV address'), $this->l->t('For another Nextcloud: https://cloud.example.com/remote.php/dav/files/USERNAME')),
			$this->feld('nutzer', 'text', $this->l->t('User name')),
			$this->feld('passwort', 'geheim', $this->l->t('Password'), $this->l->t('For another Nextcloud, create an app password there under Settings → Security.')),
			$this->ordnerfeld(),
			$this->eigenesNetz(),
			$this->ohneTls(),
		];
	}

	/** @return list<Feld> */
	private function sftp(): array {
		return [
			$this->feld('server', 'text', $this->l->t('Server')),
			$this->feld('port', 'zahl', $this->l->t('Port'), vorgabe: 22),
			$this->feld('nutzer', 'text', $this->l->t('User name')),
			$this->feld('anmeldung', 'auswahl', $this->l->t('Sign in with'), vorgabe: 'passwort', optionen: [
				['wert' => 'passwort', 'titel' => $this->l->t('Password')],
				['wert' => 'schluessel', 'titel' => $this->l->t('Private key')],
			]),
			$this->feld('passwort', 'geheim', $this->l->t('Password'), nurWenn: ['feld' => 'anmeldung', 'wert' => 'passwort']),
			$this->feld('privater_schluessel', 'geheim_mehrzeilig', $this->l->t('Private key'), nurWenn: ['feld' => 'anmeldung', 'wert' => 'schluessel']),
			$this->feld('kennwort', 'geheim', $this->l->t('Passphrase of the key'), pflicht: false, nurWenn: ['feld' => 'anmeldung', 'wert' => 'schluessel']),
			$this->ordnerfeld($this->l->t('Starts in the home folder of the user. With a slash at the beginning it is an absolute path.')),
			$this->feld('host_schluessel', 'host_schluessel', $this->l->t('Host key of the server'), $this->l->t('Compare the fingerprint with the one your provider states. After that, only this server is accepted.')),
			$this->eigenesNetz(),
		];
	}

	/** @return list<Feld> */
	private function ftp(): array {
		return [
			$this->feld('server', 'text', $this->l->t('Server')),
			$this->feld('port', 'zahl', $this->l->t('Port'), vorgabe: 21),
			$this->feld('verschluesselung', 'auswahl', $this->l->t('Encryption'), vorgabe: FtpZiel::TLS_EXPLIZIT, optionen: [
				['wert' => FtpZiel::TLS_EXPLIZIT, 'titel' => $this->l->t('FTPS (usual, port 21)')],
				['wert' => FtpZiel::TLS_IMPLIZIT, 'titel' => $this->l->t('FTPS, encrypted from the start (port 990)')],
				['wert' => FtpZiel::TLS_KEINE, 'titel' => $this->l->t('None')],
			]),
			$this->ohneTls(['feld' => 'verschluesselung', 'wert' => FtpZiel::TLS_KEINE]),
			$this->feld('nutzer', 'text', $this->l->t('User name')),
			$this->feld('passwort', 'geheim', $this->l->t('Password')),
			$this->ordnerfeld($this->l->t('Starts in the home folder of the user. With a slash at the beginning it is an absolute path.')),
			$this->eigenesNetz(),
		];
	}

	/** @return list<Feld> */
	private function smb(): array {
		return [
			$this->feld('server', 'text', $this->l->t('Server')),
			$this->feld('freigabe', 'text', $this->l->t('Share name')),
			$this->feld('arbeitsgruppe', 'text', $this->l->t('Domain or workgroup'), pflicht: false),
			$this->feld('nutzer', 'text', $this->l->t('User name')),
			$this->feld('passwort', 'geheim', $this->l->t('Password')),
			$this->ordnerfeld(),
			$this->eigenesNetz(),
		];
	}

	/** @return list<Feld> */
	private function ordner(): array {
		return [
			$this->feld('pfad', 'text', $this->l->t('Folder'), $this->l->t('Full path, for example /mnt/backup. The folder must exist, and the web server user must be able to write to it.')),
		];
	}

	/** @return Feld */
	private function ordnerfeld(string $hinweis = ''): array {
		return $this->feld('ordner', 'text', $this->l->t('Folder'), $hinweis !== '' ? $hinweis : $this->l->t('Is created if it does not exist.'), false, self::ORDNERNAME);
	}

	/** @return Feld */
	private function eigenesNetz(): array {
		return $this->feld('eigenes_netz', 'schalter', $this->l->t('Storage is in my own network'), $this->l->t('Needed for private addresses such as 192.168.…'), false, false);
	}

	/**
	 * @param array{feld: string, wert: string}|null $nurWenn
	 * @return Feld
	 */
	private function ohneTls(?array $nurWenn = null): array {
		return $this->feld('ohne_tls', 'schalter', $this->l->t('Allow a connection without encryption'), $this->l->t('User name and password can then be read on the way to the server. The backup itself stays encrypted.'), false, false, nurWenn: $nurWenn);
	}

	/**
	 * @param list<array{wert: string, titel: string}> $optionen
	 * @param array{feld: string, wert: string}|null $nurWenn
	 * @return Feld
	 */
	private function feld(string $name, string $typ, string $titel, string $hinweis = '', bool $pflicht = true, string|int|bool $vorgabe = '', array $optionen = [], ?array $nurWenn = null): array {
		return ['name' => $name, 'typ' => $typ, 'titel' => $titel, 'hinweis' => $hinweis, 'pflicht' => $pflicht, 'vorgabe' => $vorgabe, 'optionen' => $optionen, 'nur_wenn' => $nurWenn];
	}
}
