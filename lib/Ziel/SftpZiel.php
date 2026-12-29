<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\NoSupportedAlgorithmsException;
use phpseclib3\Exception\TimeoutException;
use phpseclib3\Exception\UnableToConnectException;
use phpseclib3\Net\SFTP;

/**
 * SFTP über phpseclib 3. Der Host-Schlüssel wird vor der Anmeldung verglichen: Ein fremder Server bekommt weder Passwort noch
 * Unterschrift zu sehen. Ausnahmen von phpseclib werden nie angehängt, in ihren Aufrufdaten kann das Passwort stehen.
 */
final class SftpZiel extends Baumziel {
	/** Sekunden ohne Antwort. Auf langsamen Leitungen liegt erst noch das ganze Sendefenster (2 MiB) vor der Antwort. */
	private const WARTEN = 180;
	private const ART_ORDNER = 2;
	private const ART_DATEI = 1;

	private ?BegrenztesSftp $sftp = null;

	/** @param string $schluessel privater Schlüssel (PEM, OpenSSH oder PuTTY); leer = Anmeldung mit Passwort */
	public function __construct(
		private Serveradresse $adresse,
		private IL10N $l,
		private string $server,
		private int $port,
		private bool $eigenesNetz,
		private string $nutzer,
		#[\SensitiveParameter]
		private string $passwort,
		#[\SensitiveParameter]
		private string $schluessel,
		#[\SensitiveParameter]
		private string $kennwort,
		string $ordner,
		private ?HostSchluessel $erwartet,
	) {
		parent::__construct(strlen($ordner) > 1 ? rtrim($ordner, '/') : $ordner);
	}

	/**
	 * Host-Schlüssel ohne Anmeldung holen, damit der Admin ihn bestätigen kann.
	 *
	 * @throws ZielFehler
	 */
	public function hostSchluessel(): HostSchluessel {
		try {
			$sftp = $this->aufbauen();
			$schluessel = $this->vorzeigen($sftp);
			$sftp->disconnect();
			return $schluessel;
		} catch (ZielFehler $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw $this->netzfehler($e);
		}
	}

	#[\Override]
	public function lesen(string $name): string {
		$pfad = $this->geprueft($name);
		return $this->mit(function (SFTP $sftp) use ($pfad): string {
			$inhalt = $sftp->get($pfad, false, 0, -1, function (int $bisher): void {
				if ($bisher > CurlFehler::MAX_LESEN) {
					throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The file is larger than allowed.'));
				}
			});
			return is_string($inhalt) ? $inhalt : throw $this->fehler($sftp);
		});
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$pfad = $this->geprueft($name);
		if ($laenge <= 0) {
			return '';
		}
		return $this->mit(function (SFTP $sftp) use ($pfad, $ab, $laenge): string {
			$inhalt = $sftp->get($pfad, false, $ab, $laenge);
			return is_string($inhalt) ? Teilstueck::pruefen($inhalt, $laenge, $this->l) : throw $this->fehler($sftp);
		});
	}

	#[\Override]
	public function groesse(string $name): ?int {
		$pfad = $this->geprueft($name);
		return $this->mit(function (SFTP $sftp) use ($pfad): ?int {
			$werte = $this->angaben($sftp, $pfad);
			return $werte === null ? null : self::zahl($werte, 'size');
		});
	}

	#[\Override]
	public function platz(): array {
		return $this->mit(function (SFTP $sftp): array {
			$frei = $this->frei($sftp, $this->pfad(''));
			return $frei === null
				? ['belegt' => null, 'gesamt' => null]
				: ['belegt' => $frei['belegt'], 'gesamt' => $frei['belegt'] + $frei['frei']];
		});
	}

	#[\Override]
	public function schliessen(): void {
		try {
			$this->sftp?->disconnect();
		} catch (\Throwable) {
			// Die Verbindung ist ohnehin zu Ende
		}
		$this->sftp = null;
	}

	#[\Override]
	protected function eintraege(string $ordner): iterable {
		return $this->mit(function (BegrenztesSftp $sftp) use ($ordner): array {
			$liste = $sftp->auflisten($ordner === '' ? '.' : $ordner);
			if ($liste === false) {
				$fehler = $this->fehler($sftp);
				return $fehler->getMessage() === ZielFehler::FEHLT ? [] : throw $fehler;
			}
			$aus = [];
			/** @var mixed $angabe */
			foreach ($liste as $name => $angabe) {
				$werte = (array)$angabe;
				$art = self::zahl($werte, 'type');
				// Verknüpfungen und Sonderdateien nicht: Dahinter kann etwas Fremdes liegen
				if ($art === self::ART_ORDNER || $art === self::ART_DATEI) {
					$aus[] = [
						'name' => (string)$name,
						'ordner' => $art === self::ART_ORDNER,
						'groesse' => self::zahl($werte, 'size'),
						'zeit' => self::zahl($werte, 'mtime'),
					];
				}
			}
			return $aus;
		});
	}

	#[\Override]
	protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		$fehler = $this->mit(fn (SFTP $sftp): ?ZielFehler => $sftp->put($pfad, $inhalt) ? null : $this->fehler($sftp));
		if ($fehler === null) {
			return;
		}
		// phpseclib schickt viele Stücke auf einmal und liest nach dem ersten Fehler die übrigen Antworten nicht mehr; die nächsten
		// Aufrufe hielten sie für ihre eigenen
		$this->schliessen();
		if ($fehler->getMessage() === ZielFehler::SERVER) {
			// OpenSSH meldet eine volle Platte nur als „Failure“: nachsehen, ob der Platz gereicht hätte
			$frei = $this->mit(fn (SFTP $sftp): ?array => $this->frei($sftp, $this->pfad('')));
			if ($frei !== null && $frei['frei'] < strlen($inhalt)) {
				throw new ZielFehler(ZielFehler::VOLL, $fehler->serverText());
			}
		}
		throw $fehler;
	}

	#[\Override]
	protected function umbenennen(string $von, string $nach): void {
		$this->mit(function (SFTP $sftp) use ($von, $nach): void {
			try {
				if ($sftp->posix_rename($von, $nach)) {
					return;
				}
				throw $this->fehler($sftp);
			} catch (ZielFehler|ConnectionClosedException|TimeoutException $e) {
				throw $e;
			} catch (\RuntimeException) {
				// Erweiterung fehlt: einfaches Umbenennen, das eine vorhandene Datei nicht ersetzt
			}
			if ($sftp->rename($von, $nach)) {
				return;
			}
			$fehler = $this->fehler($sftp);
			if ($this->angaben($sftp, $nach) === null) {
				throw $fehler;
			}
			$alt = Zielname::zwischenname($nach);
			if (!$sftp->rename($nach, $alt)) {
				throw $this->fehler($sftp);
			}
			if (!$sftp->rename($von, $nach)) {
				$fehler = $this->fehler($sftp);
				$sftp->rename($alt, $nach);
				throw $fehler;
			}
			$sftp->delete($alt, false);
		});
	}

	#[\Override]
	protected function entfernen(string $pfad): void {
		$this->mit(function (SFTP $sftp) use ($pfad): void {
			// false: niemals einen Ordner samt Inhalt löschen
			if (!$sftp->delete($pfad, false)) {
				$fehler = $this->fehler($sftp);
				if ($fehler->getMessage() !== ZielFehler::FEHLT) {
					throw $fehler;
				}
			}
		});
	}

	#[\Override]
	protected function ordnerDa(string $ordner): bool {
		return $this->mit(function (SFTP $sftp) use ($ordner): bool {
			$werte = $this->angaben($sftp, $ordner);
			return $werte !== null && self::zahl($werte, 'type') === self::ART_ORDNER;
		});
	}

	#[\Override]
	protected function ordnerAnlegen(string $ordner): void {
		$this->mit(function (SFTP $sftp) use ($ordner): void {
			if (!$sftp->mkdir($ordner)) {
				throw $this->fehler($sftp);
			}
		});
	}

	/**
	 * @template T
	 * @param \Closure(BegrenztesSftp): T $tun
	 * @return T
	 * @throws ZielFehler
	 */
	private function mit(\Closure $tun): mixed {
		try {
			return $tun($this->verbinden());
		} catch (ZielFehler $e) {
			// Außer nach einem klaren „fehlt“ oder „darf nicht“ können noch Antworten ausstehen
			if (!in_array($e->getMessage(), [ZielFehler::FEHLT, ZielFehler::RECHTE], true)) {
				$this->schliessen();
			}
			throw $e;
		} catch (\Throwable $e) {
			// Nach einem Netzfehler ist der Zustand der Verbindung unbekannt; der nächste Aufruf baut eine neue auf
			$this->sftp = null;
			throw $this->netzfehler($e);
		}
	}

	private function verbinden(): BegrenztesSftp {
		if ($this->sftp !== null && $this->sftp->isConnected()) {
			return $this->sftp;
		}
		if ($this->erwartet === null) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The host key of the server has not been confirmed yet.'));
		}
		$anmeldung = $this->schluessel === '' ? $this->passwort : $this->privaterSchluessel();
		$sftp = $this->aufbauen();
		$sftp->setPreferredAlgorithms(['hostkey' => $this->erwartet->verfahren()]);
		try {
			$gezeigt = $this->vorzeigen($sftp);
		} catch (NoSupportedAlgorithmsException) {
			// Der Server hat keinen Schlüssel dieser Art mehr
			throw $this->hostSchluesselAnders(null);
		}
		if (!$this->erwartet->gleich($gezeigt)) {
			$sftp->disconnect();
			throw $this->hostSchluesselAnders($gezeigt);
		}
		$sftp->setTimeout(self::WARTEN);
		if (!$sftp->login($this->nutzer, $anmeldung)) {
			$sftp->disconnect();
			throw new ZielFehler(ZielFehler::ANMELDUNG, $this->l->t('The server rejects the user name, password or key.'));
		}
		$this->sftp = $sftp;
		return $sftp;
	}

	/** Verbunden wird erst beim ersten Zugriff, und bis der Host-Schlüssel da ist, gilt die kurze Frist: Ein stummer Server hielte sonst drei Minuten auf. */
	private function aufbauen(): BegrenztesSftp {
		$ip = $this->adresse->pruefen($this->server, $this->eigenesNetz);
		Laufzeitpakete::laden();
		$sftp = new BegrenztesSftp(Serveradresse::fuerUrl($ip), $this->port, CurlFehler::VERBINDEN);
		$sftp->disableStatCache();
		return $sftp;
	}

	private function vorzeigen(SFTP $sftp): HostSchluessel {
		$text = $sftp->getServerPublicHostKey();
		$schluessel = is_string($text) ? HostSchluessel::lesen($text) : null;
		return $schluessel ?? throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server shows no valid host key.'));
	}

	private function hostSchluesselAnders(?HostSchluessel $gezeigt): ZielFehler {
		return new ZielFehler(ZielFehler::EINSTELLUNG, trim($this->l->t('The host key of the server has changed. Someone may be intercepting the connection. Check the server before you confirm the new key.')
			. ' ' . ($gezeigt?->fingerabdruck() ?? '')));
	}

	private function privaterSchluessel(): PrivateKey {
		Laufzeitpakete::laden();
		try {
			$schluessel = $this->kennwort === ''
				? PublicKeyLoader::load($this->schluessel)
				: PublicKeyLoader::load($this->schluessel, $this->kennwort);
		} catch (\Throwable) {
			$schluessel = null;
		}
		return $schluessel instanceof PrivateKey ? $schluessel
			: throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The private key cannot be read. Check the key and its passphrase.'));
	}

	/** @return array<array-key, mixed>|null */
	private function angaben(SFTP $sftp, string $pfad): ?array {
		$werte = $sftp->stat($pfad);
		if (is_array($werte)) {
			return $werte;
		}
		$fehler = $this->fehler($sftp);
		return $fehler->getMessage() === ZielFehler::FEHLT ? null : throw $fehler;
	}

	/** @return array{belegt: int, frei: int}|null */
	private function frei(SFTP $sftp, string $ordner): ?array {
		try {
			$werte = $sftp->statvfs($ordner === '' ? '.' : $ordner);
		} catch (ConnectionClosedException|TimeoutException $e) {
			throw $e;
		} catch (\RuntimeException|\UnexpectedValueException) {
			// Erweiterung fehlt, oder den Ordner gibt es noch nicht
			return null;
		}
		if (!is_array($werte)) {
			return null;
		}
		$block = self::zahl($werte, 'frsize');
		return [
			'belegt' => $block * max(0, self::zahl($werte, 'blocks') - self::zahl($werte, 'bfree')),
			'frei' => $block * self::zahl($werte, 'bavail'),
		];
	}

	/** @param array<array-key, mixed> $werte */
	private static function zahl(array $werte, string $name): int {
		/** @var mixed $wert */
		$wert = $werte[$name] ?? null;
		return is_int($wert) || is_float($wert) || is_string($wert) ? (int)$wert : 0;
	}

	/** Letzte Fehlerantwort des Servers, z. B. „NET_SFTP_STATUS_PERMISSION_DENIED: Permission denied“ */
	private function fehler(SFTP $sftp): ZielFehler {
		$text = $sftp->getLastSFTPError();
		$code = match (true) {
			str_contains($text, 'NO_SUCH_FILE'), str_contains($text, 'NO_SUCH_PATH') => ZielFehler::FEHLT,
			str_contains($text, 'NO_SPACE_ON_FILESYSTEM'), str_contains($text, 'QUOTA_EXCEEDED'), Servertext::klingtVoll($text) => ZielFehler::VOLL,
			str_contains($text, 'PERMISSION_DENIED'), str_contains($text, 'WRITE_PROTECT') => ZielFehler::RECHTE,
			str_contains($text, 'NO_CONNECTION'), str_contains($text, 'CONNECTION_LOST') => ZielFehler::VERBINDUNG,
			default => ZielFehler::SERVER,
		};
		return new ZielFehler($code, Servertext::saeubern(str_replace('NET_SFTP_STATUS_', '', $text), [$this->passwort, $this->kennwort]));
	}

	/** Ohne den Text der Bibliothek: Mit ihm verriete die Abfrage des Host-Schlüssels, was hinter jedem Port im internen Netz antwortet. */
	private function netzfehler(\Throwable $e): ZielFehler {
		$meldung = match (true) {
			$e instanceof TimeoutException, str_contains($e->getMessage(), 'timed out') => $this->l->t('The server did not answer in time.'),
			$e instanceof UnableToConnectException, $e instanceof NoSupportedAlgorithmsException => $this->l->t('The server does not accept the connection.'),
			default => $this->l->t('The connection to the server was interrupted.'),
		};
		return new ZielFehler(ZielFehler::VERBINDUNG, $meldung);
	}
}
