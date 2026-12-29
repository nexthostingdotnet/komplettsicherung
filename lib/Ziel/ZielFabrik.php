<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClientService;
use OCP\ICertificateManager;
use OCP\IL10N;
use OCP\Security\ICrypto;

/**
 * Einziger Zugang zu den Speicherzielen: Einstellungen prüfen, speichern und daraus ein Ziel öffnen.
 *
 * Zugangsdaten liegen mit ICrypto verschlüsselt in den App-Einstellungen. Nach außen geht nur, ob sie gesetzt sind.
 * Der Aufrufer stellt sicher, dass nur echte Admins hierher kommen.
 *
 * @psalm-import-type Art from Zielarten
 * @psalm-api
 */
class ZielFabrik implements ZielQuelle {
	private const SCHLUESSEL = 'speicherziel';

	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
		private IClientService $clients,
		private ICertificateManager $zertifikate,
		private Zielarten $arten,
		private Eingabepruefung $eingaben,
		private Ordnerpruefung $ordner,
		private Serveradresse $adresse,
		private IL10N $l,
	) {
	}

	/**
	 * Alle Speicherarten mit ihren Feldern, für das Formular.
	 *
	 * @return list<Art>
	 */
	public function arten(): array {
		return $this->arten->alle();
	}

	/**
	 * Das gespeicherte Ziel öffnen. Verbunden wird erst beim ersten Zugriff.
	 *
	 * @throws ZielFehler einstellung, wenn noch keines eingerichtet ist oder die Zugangsdaten nicht mehr lesbar sind
	 */
	#[\Override]
	public function oeffnen(): Speicherziel {
		$stand = $this->laden();
		if ($stand === null) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('No storage is set up yet.'));
		}
		$geheim = $this->entschluesseln($stand['geheim']);
		if ($geheim === null) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The stored credentials cannot be read. Enter them again.'));
		}
		return $this->bauen($stand['art'], $stand['werte'], $geheim);
	}

	/**
	 * Ein Ziel aus Eingaben öffnen, ohne sie zu speichern (für „Verbindung prüfen“). Leere Geheimnisse übernimmt es wie
	 * speichern() aus dem gespeicherten Stand.
	 *
	 * @param array<array-key, mixed> $eingaben Feldname => Wert
	 * @throws ZielFehler EingabeFehler mit Meldungen je Feld
	 */
	public function entwurf(string $art, #[\SensitiveParameter] array $eingaben): Speicherziel {
		$sauber = $this->pruefen($art, $eingaben);
		return $this->bauen($art, $sauber['werte'], $sauber['geheim']);
	}

	/**
	 * @param array<array-key, mixed> $eingaben Feldname => Wert; ein leeres Geheimnis behält das gespeicherte, solange die Felder
	 *                                          aus Zielarten::BINDUNG gleich bleiben
	 * @throws ZielFehler EingabeFehler mit Meldungen je Feld
	 */
	public function speichern(string $art, #[\SensitiveParameter] array $eingaben): void {
		$sauber = $this->pruefen($art, $eingaben);
		$geheim = $this->crypto->encrypt(json_encode($sauber['geheim'], JSON_THROW_ON_ERROR));
		$stand = json_encode(['art' => $art, 'werte' => $sauber['werte'], 'geheim' => $geheim], JSON_THROW_ON_ERROR);
		$this->config->setAppValueString(self::SCHLUESSEL, $stand, true, true);
	}

	/**
	 * Gespeicherter Stand für die Oberfläche, ohne Geheimnisse.
	 *
	 * @return array{art: string, werte: array<string, string|int|bool>, gesetzt: array<string, bool>, fingerabdruck: string, hinweise: list<array{code: string, text: string}>}|null
	 */
	public function gespeichert(): ?array {
		$stand = $this->laden();
		if ($stand === null) {
			return null;
		}
		$geheim = $this->entschluesseln($stand['geheim']) ?? [];
		$gesetzt = [];
		foreach ($this->arten->felder($stand['art']) as $feld) {
			if ($feld['typ'] === 'geheim' || $feld['typ'] === 'geheim_mehrzeilig') {
				$gesetzt[$feld['name']] = ($geheim[$feld['name']] ?? '') !== '';
			}
		}
		return [
			'art' => $stand['art'],
			'werte' => $stand['werte'],
			'gesetzt' => $gesetzt,
			'fingerabdruck' => HostSchluessel::lesen(self::text($stand['werte'], 'host_schluessel'))?->fingerabdruck() ?? '',
			'hinweise' => $this->hinweise($stand['art'], $stand['werte']),
		];
	}

	/**
	 * Warnungen, die das Einrichten nicht verhindern. Codes: gleiche_platte, ohne_tls.
	 *
	 * @param array<array-key, mixed> $werte
	 * @return list<array{code: string, text: string}>
	 */
	public function hinweise(string $art, #[\SensitiveParameter] array $werte): array {
		$aus = [];
		if ($art === Zielarten::ORDNER && $this->ordner->gleichePlatte(self::text($werte, 'pfad'))) {
			$aus[] = ['code' => 'gleiche_platte', 'text' => $this->l->t('This folder is on the same drive as your Nextcloud. If the drive fails, the backup is lost too.')];
		}
		$offen = self::text($werte, 'verschluesselung') === FtpZiel::TLS_KEINE
			|| str_starts_with(self::text($werte, 'endpunkt'), 'http://') || str_starts_with(self::text($werte, 'adresse'), 'http://');
		if ($offen) {
			$aus[] = ['code' => 'ohne_tls', 'text' => $this->l->t('The connection to the storage is not encrypted. Others on the way can read the user name and password.')];
		}
		return $aus;
	}

	/**
	 * Host-Schlüssel eines SFTP-Servers holen, ohne sich anzumelden. Der Admin vergleicht den Fingerabdruck; bestätigt er ihn,
	 * kommt „schluessel“ als Feld host_schluessel in entwurf() und speichern().
	 *
	 * @return array{art: string, fingerabdruck: string, schluessel: string, geaendert: bool} geaendert: weicht vom gespeicherten ab
	 * @throws ZielFehler
	 */
	public function hostSchluessel(string $server, int $port, bool $eigenesNetz): array {
		$ziel = new SftpZiel($this->adresse, $this->l, trim($server), $port, $eigenesNetz, '', '', '', '', '', null);
		$gezeigt = $ziel->hostSchluessel();
		$stand = $this->laden();
		$bekannt = null;
		if ($stand !== null && self::text($stand['werte'], 'server') === trim($server) && self::zahl($stand['werte'], 'port') === $port) {
			$bekannt = HostSchluessel::lesen(self::text($stand['werte'], 'host_schluessel'));
		}
		return [
			'art' => $gezeigt->art(),
			'fingerabdruck' => $gezeigt->fingerabdruck(),
			'schluessel' => $gezeigt->text(),
			'geaendert' => $bekannt !== null && !$bekannt->gleich($gezeigt),
		];
	}

	/** Einstellungen und Zugangsdaten löschen. Die Sicherungen am Ziel bleiben. */
	public function vergessen(): void {
		$this->config->deleteAppValue(self::SCHLUESSEL);
	}

	/**
	 * @param array<string, string|int|bool> $werte
	 * @param array<string, string> $geheim
	 * @throws ZielFehler
	 */
	private function bauen(string $art, array $werte, #[\SensitiveParameter] array $geheim): Speicherziel {
		$eigenesNetz = ($werte['eigenes_netz'] ?? false) === true;
		$ordner = self::text($werte, 'ordner');
		return match ($art) {
			Zielarten::S3 => new S3Ziel(
				new HttpVerbindung($this->clients, $this->adresse, $this->l, $eigenesNetz),
				$this->l,
				self::text($werte, 'endpunkt'),
				self::text($werte, 'region'),
				self::text($werte, 'bucket'),
				$ordner,
				self::text($werte, 'schluessel_id'),
				$geheim['geheimer_schluessel'] ?? '',
				($werte['pfadstil'] ?? true) === true,
			),
			Zielarten::WEBDAV => new WebdavZiel(
				new HttpVerbindung($this->clients, $this->adresse, $this->l, $eigenesNetz),
				$this->l,
				self::text($werte, 'adresse'),
				self::text($werte, 'nutzer'),
				$geheim['passwort'] ?? '',
				$ordner,
			),
			Zielarten::SFTP => new SftpZiel(
				$this->adresse,
				$this->l,
				self::text($werte, 'server'),
				self::zahl($werte, 'port'),
				$eigenesNetz,
				self::text($werte, 'nutzer'),
				$geheim['passwort'] ?? '',
				$geheim['privater_schluessel'] ?? '',
				$geheim['kennwort'] ?? '',
				$ordner,
				HostSchluessel::lesen(self::text($werte, 'host_schluessel')),
			),
			Zielarten::FTP => new FtpZiel(
				$this->adresse,
				$this->l,
				self::text($werte, 'server'),
				self::zahl($werte, 'port'),
				$eigenesNetz,
				self::text($werte, 'verschluesselung'),
				$this->zertifikate->getAbsoluteBundlePath(),
				self::text($werte, 'nutzer'),
				$geheim['passwort'] ?? '',
				$ordner,
			),
			Zielarten::SMB => new SmbZiel(
				$this->adresse,
				$this->l,
				self::text($werte, 'server'),
				self::text($werte, 'freigabe'),
				$eigenesNetz,
				self::text($werte, 'arbeitsgruppe'),
				self::text($werte, 'nutzer'),
				$geheim['passwort'] ?? '',
				$ordner,
			),
			Zielarten::ORDNER => new OrdnerZiel($this->l, self::text($werte, 'pfad')),
			default => throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('Unknown kind of storage.')),
		};
	}

	/**
	 * Ein leeres Geheimnis übernimmt das gespeicherte, aber nur, wenn es an dieselbe Stelle geht.
	 *
	 * @param array<array-key, mixed> $eingaben
	 * @return array{werte: array<string, string|int|bool>, geheim: array<string, string>}
	 * @throws ZielFehler
	 */
	private function pruefen(string $art, #[\SensitiveParameter] array $eingaben): array {
		$stand = $this->laden();
		$geheim = $stand !== null && $stand['art'] === $art ? $this->entschluesseln($stand['geheim']) ?? [] : [];
		$sauber = $this->eingaben->pruefen($art, $eingaben, $geheim);
		foreach (Zielarten::BINDUNG[$art] ?? [] as $feld) {
			// erst nach dem Bereinigen vergleichen, sonst wäre „s3.example.com“ etwas anderes als „https://s3.example.com“
			if ($geheim !== [] && $sauber['werte'][$feld] !== ($stand['werte'][$feld] ?? null)) {
				return $this->eingaben->pruefen($art, $eingaben, []);
			}
		}
		return $sauber;
	}

	/** @return array{art: string, werte: array<string, string|int|bool>, geheim: string}|null */
	private function laden(): ?array {
		/** @var mixed $d */
		$d = json_decode($this->config->getAppValueString(self::SCHLUESSEL, '', true), true);
		if (!is_array($d) || !isset($d['art'], $d['werte'], $d['geheim']) || !is_string($d['art']) || !is_array($d['werte']) || !is_string($d['geheim'])) {
			return null;
		}
		$werte = [];
		/** @var mixed $wert */
		foreach ($d['werte'] as $name => $wert) {
			if (is_string($name) && (is_string($wert) || is_int($wert) || is_bool($wert))) {
				$werte[$name] = $wert;
			}
		}
		return ['art' => $d['art'], 'werte' => $werte, 'geheim' => $d['geheim']];
	}

	/** @return array<string, string>|null null = nicht lesbar („secret“ in config.php geändert) */
	private function entschluesseln(string $geheim): ?array {
		try {
			/** @var mixed $d */
			$d = json_decode($this->crypto->decrypt($geheim), true);
		} catch (\Throwable) {
			return null;
		}
		if (!is_array($d)) {
			return null;
		}
		$aus = [];
		/** @var mixed $wert */
		foreach ($d as $name => $wert) {
			if (is_string($name) && is_string($wert)) {
				$aus[$name] = $wert;
			}
		}
		return $aus;
	}

	/** @param array<array-key, mixed> $werte */
	private static function text(array $werte, string $name): string {
		/** @var mixed $wert */
		$wert = $werte[$name] ?? '';
		return is_string($wert) ? $wert : '';
	}

	/** @param array<array-key, mixed> $werte */
	private static function zahl(array $werte, string $name): int {
		/** @var mixed $wert */
		$wert = $werte[$name] ?? 0;
		return is_int($wert) ? $wert : 0;
	}
}
