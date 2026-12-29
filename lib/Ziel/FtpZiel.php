<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** FTP und FTPS über ext-curl. Die Verbindung bleibt über alle Aufrufe offen, soweit curl das kann. */
final class FtpZiel extends Baumziel {
	public const TLS_EXPLIZIT = 'explizit';
	public const TLS_IMPLIZIT = 'implizit';
	public const TLS_KEINE = 'keine';

	private ?\CurlHandle $curl = null;
	/** geprüfte Adresse des Servers, bis zum nächsten Verbindungsfehler */
	private ?string $ip = null;
	/** Antwortzeilen des Servers im letzten Aufruf */
	private string $antworten = '';
	private bool $ohneMlsd = false;
	/** curl verwendet die Verbindung nicht wieder, siehe erhaltPruefen() */
	private bool $einzeln = false;
	private int $eigenerPort = 0;
	private int $zuletzt = 0;

	/** @param string $zertifikate Datei mit vertrauenswürdigen Zertifikaten (Nextclouds eigene Liste) */
	public function __construct(
		private Serveradresse $adresse,
		private IL10N $l,
		private string $server,
		private int $port,
		private bool $eigenesNetz,
		private string $tls,
		private string $zertifikate,
		private string $nutzer,
		#[\SensitiveParameter]
		private string $passwort,
		string $ordner,
	) {
		parent::__construct(strlen($ordner) > 1 ? rtrim($ordner, '/') : $ordner);
	}

	#[\Override]
	public function lesen(string $name): string {
		return $this->ausfuehren($this->geprueft($name), [], CurlFehler::MAX_LESEN);
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$pfad = $this->geprueft($name);
		if ($laenge <= 0) {
			return '';
		}
		$bereich = (string)$ab . '-' . (string)($ab + $laenge - 1);
		return Teilstueck::pruefen($this->ausfuehren($pfad, [CURLOPT_RANGE => $bereich], $laenge), $laenge, $this->l);
	}

	#[\Override]
	public function groesse(string $name): ?int {
		try {
			$this->ausfuehren($this->geprueft($name), [CURLOPT_NOBODY => true]);
		} catch (ZielFehler $e) {
			return $e->getMessage() === ZielFehler::FEHLT ? null : throw $e;
		}
		$groesse = $this->curl === null ? -1 : (int)curl_getinfo($this->curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
		return $groesse >= 0 ? $groesse : throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The server does not state the size of the file.'));
	}

	#[\Override]
	public function platz(): array {
		return ['belegt' => null, 'gesamt' => null];
	}

	#[\Override]
	public function schliessen(): void {
		$this->curl = null;
	}

	#[\Override]
	protected function eintraege(string $ordner): iterable {
		$mlsd = !$this->ohneMlsd;
		try {
			$text = $this->ausfuehren($ordner, $mlsd ? [CURLOPT_CUSTOMREQUEST => 'MLSD'] : [], CurlFehler::MAX_LESEN, ordner: true);
		} catch (ZielFehler $e) {
			if ($e->getMessage() === ZielFehler::FEHLT) {
				return;
			}
			if (!$mlsd || !in_array($this->status(), [500, 501, 502, 504], true)) {
				throw $e;
			}
			// Server ohne MLSD (z. B. vsftpd)
			$this->ohneMlsd = true;
			$mlsd = false;
			$text = $this->ausfuehren($ordner, [], CurlFehler::MAX_LESEN, ordner: true);
		}
		for ($ab = 0, $ganz = strlen($text); $ab < $ganz; $ab = $ende + 1) {
			$ende = strpos($text, "\n", $ab);
			$ende = $ende === false ? $ganz : $ende;
			$zeile = rtrim(substr($text, $ab, $ende - $ab), "\r");
			$eintrag = $mlsd ? FtpListe::mlsd($zeile) : FtpListe::list($zeile);
			if ($eintrag !== null) {
				yield $eintrag;
			}
		}
	}

	#[\Override]
	protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		try {
			$this->hochladen($pfad, $inhalt);
		} catch (ZielFehler $e) {
			if ($e->getMessage() === ZielFehler::VERBINDUNG) {
				$this->vollPruefen($pfad, strlen($inhalt));
			}
			throw $e;
		}
	}

	/**
	 * Ist der Speicher voll, schließen viele Server mitten im Senden die Datenverbindung, und curl liest die Antwort dazu nicht
	 * mehr. Ist das Übrige klein genug, passt es noch in die Leitung, und der Grund kommt an. Darum mit halbierten Abständen die
	 * Größe suchen, die gerade nicht mehr passt. Scheitert schon das kleinste Stück, liegt es wirklich an der Verbindung.
	 *
	 * @throws ZielFehler nur „voll“
	 */
	private function vollPruefen(string $pfad, int $groesse): void {
		$passt = 0;
		$zuviel = $groesse;
		$probe = min(65536, $groesse);
		$ende = hrtime(true) + 20_000_000_000;
		while ($zuviel - $passt > 65536 && hrtime(true) < $ende) {
			try {
				// Nicht jeder Server ersetzt oder verlängert vorhandene Dateien
				$this->entfernen($pfad);
				$this->hochladen($pfad, str_repeat("\0", $probe));
				$passt = $probe;
			} catch (ZielFehler $e) {
				if ($e->getMessage() === ZielFehler::VOLL) {
					throw $e;
				}
				if ($e->getMessage() !== ZielFehler::VERBINDUNG || $passt === 0) {
					return;
				}
				$zuviel = $probe;
			}
			$probe = intdiv($passt + $zuviel, 2);
		}
	}

	private function hochladen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		$ab = 0;
		$this->ausfuehren($pfad, [
			CURLOPT_UPLOAD => true,
			CURLOPT_INFILESIZE => strlen($inhalt),
			CURLOPT_READFUNCTION => static function (mixed $_curl, mixed $_datei, int $laenge) use (&$ab, $inhalt): string {
				$stueck = substr($inhalt, $ab, $laenge);
				$ab += strlen($stueck);
				return $stueck;
			},
		], strlen($inhalt));
	}

	#[\Override]
	protected function umbenennen(string $von, string $nach): void {
		try {
			$this->befehle(['RNFR ' . $von, 'RNTO ' . $nach]);
			return;
		} catch (ZielFehler $e) {
			// Manche Server ersetzen beim Umbenennen keine vorhandene Datei
			if (!in_array($e->getMessage(), [ZielFehler::RECHTE, ZielFehler::FEHLT, ZielFehler::SERVER], true) || !$this->da($nach)) {
				throw $e;
			}
		}
		$alt = Zielname::zwischenname($nach);
		$this->befehle(['RNFR ' . $nach, 'RNTO ' . $alt]);
		try {
			$this->befehle(['RNFR ' . $von, 'RNTO ' . $nach]);
		} catch (ZielFehler $e) {
			$this->befehle(['RNFR ' . $alt, 'RNTO ' . $nach]);
			throw $e;
		}
		$this->entfernen($alt);
	}

	#[\Override]
	protected function entfernen(string $pfad): void {
		try {
			$this->befehle(['DELE ' . $pfad]);
		} catch (ZielFehler $e) {
			// 550 heißt „fehlt“ oder „darf nicht“; der Text ist je Server anders, also nachsehen
			if (in_array($e->getMessage(), [ZielFehler::FEHLT, ZielFehler::RECHTE], true) && !$this->da($pfad)) {
				return;
			}
			throw $e;
		}
	}

	#[\Override]
	protected function ordnerDa(string $ordner): bool {
		try {
			$this->ausfuehren($ordner, [CURLOPT_NOBODY => true, CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD], ordner: true);
			return true;
		} catch (ZielFehler $e) {
			return $e->getMessage() === ZielFehler::FEHLT || $e->getMessage() === ZielFehler::RECHTE ? false : throw $e;
		}
	}

	#[\Override]
	protected function ordnerAnlegen(string $ordner): void {
		try {
			$this->befehle(['MKD ' . $ordner]);
		} catch (ZielFehler $e) {
			// Der übergeordnete Ordner ist da: „550“ heißt hier „darf nicht“, auch wenn der Text es nicht sagt
			throw $e->getMessage() === ZielFehler::FEHLT ? new ZielFehler(ZielFehler::RECHTE, $e->serverText()) : $e;
		}
	}

	#[\Override]
	protected function zeit(string $pfad): ?int {
		$this->ausfuehren($pfad, [CURLOPT_NOBODY => true, CURLOPT_FILETIME => true]);
		$zeit = $this->curl === null ? -1 : (int)curl_getinfo($this->curl, CURLINFO_FILETIME);
		return $zeit > 0 ? $zeit : null;
	}

	private function da(string $pfad): bool {
		try {
			$this->ausfuehren($pfad, [CURLOPT_NOBODY => true]);
			return true;
		} catch (ZielFehler $e) {
			return $e->getMessage() === ZielFehler::FEHLT || $e->getMessage() === ZielFehler::RECHTE ? false : throw $e;
		}
	}

	/** @param list<string> $befehle Pfade darin enthalten keine Steuerzeichen (Zielname und Prüfung des Ordners) */
	private function befehle(array $befehle): void {
		// PREQUOTE statt QUOTE: läuft erst, nachdem curl wieder im Anmeldeordner steht (ordnerDa() wechselt ihn)
		$this->ausfuehren('', [CURLOPT_NOBODY => true, CURLOPT_PREQUOTE => $befehle], ordner: true);
	}

	/**
	 * @param array<int, mixed> $optionen
	 * @throws ZielFehler
	 */
	private function ausfuehren(string $pfad, array $optionen, int $bytes = 0, bool $ordner = false): string {
		if ($this->einzeln) {
			// schließt die Verbindung des letzten Aufrufs, bevor die nächste entsteht
			$this->curl = null;
		}
		$curl = $this->curl ??= curl_init();
		// Einstellungen des letzten Aufrufs weg, die Verbindung bleibt
		curl_reset($curl);
		$this->antworten = '';
		$ip = $this->ip ??= $this->adresse->pruefen($this->server, $this->eigenesNetz);
		$implizit = $this->tls === self::TLS_IMPLIZIT;
		$teile = array_map('rawurlencode', explode('/', trim($pfad, '/')));
		$url = ($implizit ? 'ftps://' : 'ftp://') . Serveradresse::fuerUrl($this->server) . '/'
			. (str_starts_with($pfad, '/') ? '%2F' : '') . implode('/', $teile) . ($ordner && trim($pfad, '/') !== '' ? '/' : '');
		curl_setopt_array($curl, $optionen + [
			CURLOPT_URL => $url,
			CURLOPT_PORT => $this->port,
			CURLOPT_RESOLVE => [$this->server . ':' . (string)$this->port . ':' . Serveradresse::fuerUrl($ip)],
			CURLOPT_PROTOCOLS => $implizit ? CURLPROTO_FTPS : CURLPROTO_FTP,
			CURLOPT_PROXY => '',
			CURLOPT_USERNAME => $this->nutzer,
			CURLOPT_PASSWORD => $this->passwort,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_NOCWD,
			// Datenverbindung nur zum selben Rechner, egal was der Server nennt
			CURLOPT_FTP_SKIP_PASV_IP => true,
			CURLOPT_CONNECTTIMEOUT => CurlFehler::VERBINDEN,
			CURLOPT_FTP_RESPONSE_TIMEOUT => CurlFehler::LEERLAUF,
			CURLOPT_TIMEOUT => CurlFehler::zeitgrenze($bytes),
			CURLOPT_LOW_SPEED_LIMIT => 1024,
			CURLOPT_LOW_SPEED_TIME => CurlFehler::LEERLAUF,
			CURLOPT_TCP_KEEPALIVE => 1,
			CURLOPT_HEADERFUNCTION => function (\CurlHandle $_curl, string $zeile): int {
				$this->antworten .= $zeile;
				// Weniger als die ganze Zeile angenommen: curl bricht ab
				return strlen($this->antworten) > CurlFehler::MAX_ANTWORT ? 0 : strlen($zeile);
			},
		] + CurlFehler::grenze(CurlFehler::MAX_LESEN));
		if ($this->tls !== self::TLS_KEINE) {
			curl_setopt_array($curl, [
				CURLOPT_USE_SSL => CURLUSESSL_ALL,
				CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
				CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_CAINFO => $this->zertifikate,
			]);
		}
		$ergebnis = curl_exec($curl);
		$nr = curl_errno($curl);
		if ($nr !== CURLE_OK) {
			$this->eigenerPort = 0;
			$fehler = $this->fehler($nr, curl_error($curl));
			if ($fehler->getMessage() === ZielFehler::VERBINDUNG) {
				$this->curl = null;
				$this->ip = null;
			}
			throw $fehler;
		}
		$this->erhaltPruefen($curl);
		return is_string($ergebnis) ? $ergebnis : '';
	}

	/**
	 * curl (zumindest 8.5) baut bei FTPS mit AUTH TLS für jeden Aufruf eine neue Verbindung auf und lässt die alten offen. Viele
	 * Server erlauben aber nur wenige gleichzeitig. Kommt trotz gerade benutzter Verbindung eine neue zustande, schließen wir ab
	 * da jede sofort.
	 */
	private function erhaltPruefen(\CurlHandle $curl): void {
		$jetzt = hrtime(true);
		$port = (int)curl_getinfo($curl, CURLINFO_LOCAL_PORT);
		// anderer eigener Port = andere Steuerverbindung; nach längerer Pause darf der Server sie auch selbst beendet haben
		if ($this->eigenerPort > 0 && $port !== $this->eigenerPort && $jetzt - $this->zuletzt < 10_000_000_000) {
			$this->einzeln = true;
		}
		$this->eigenerPort = $port;
		$this->zuletzt = $jetzt;
	}

	/** Letzter Antwortcode des Servers, 0 = keine Antwort */
	private function status(): int {
		return preg_match_all('/^(\d{3}) /m', $this->antworten, $t) > 0 ? (int)end($t[1]) : 0;
	}

	private function fehler(int $nr, string $meldung): ZielFehler {
		$status = $this->status();
		$zeilen = preg_split('/\r?\n/', trim($this->antworten)) ?: [];
		$zeile = Servertext::saeubern($status >= 400 ? (string)end($zeilen) : '', [$this->passwort]);
		$verboten = preg_match('/permission|denied|not allowed|forbidden|read.?only|prohibited/i', $zeile) === 1;
		$zuViele = preg_match('/too many|maximum|limit/i', $zeile) === 1;
		$code = match (true) {
			// curl fragt bei Teilabrufen erst die Größe ab und meldet eine fehlende Datei danach nur noch so
			$nr === 78 /* CURLE_REMOTE_FILE_NOT_FOUND */ && !$verboten => ZielFehler::FEHLT,
			$status < 400 => null,
			$status === 552, $status === 452, Servertext::klingtVoll($zeile) => ZielFehler::VOLL,
			($status === 530 || $status === 421) && $zuViele => ZielFehler::DROSSELUNG,
			$nr === 67 /* CURLE_LOGIN_DENIED */, $status === 530 => ZielFehler::ANMELDUNG,
			// 421: Server beendet die Verbindung, 425/426: Datenverbindung
			in_array($status, [421, 425, 426], true) => ZielFehler::VERBINDUNG,
			$status === 553, $verboten => ZielFehler::RECHTE,
			$status === 550 => ZielFehler::FEHLT,
			default => ZielFehler::SERVER,
		};
		if ($nr === 64 /* CURLE_USE_SSL_FAILED */) {
			return new ZielFehler(ZielFehler::EINSTELLUNG, trim($this->l->t('The server does not offer an encrypted connection (FTPS).') . ' ' . $zeile));
		}
		return $code === null ? CurlFehler::zuZielFehler($nr, $meldung, $this->l) : new ZielFehler($code, $zeile);
	}
}
