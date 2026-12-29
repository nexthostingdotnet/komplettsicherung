<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Führt das Programm smbclient aus, einen Prozess je Vorgang.
 *
 * Nextcloud bringt icewind/smb mit, das smbclient dauerhaft offen hält und dessen Bildschirmausgabe mitliest. Dabei verliert es
 * bei Listen über 4 KiB hin und wieder den Takt und liefert danach ohne Fehler leere Listen (geprüft mit 3.8.1); außerdem
 * bleibt es nach rund 500 Übertragungen stehen. Für eine Sicherung sähe das aus, als fehlten alle Dateien.
 */
final class Smbclient {
	private const ORTE = ['/usr/bin', '/usr/local/bin', '/bin', '/opt/bin'];
	private const STUECK = 262144;
	/**
	 * Schutz der Verbindung, bester zuerst. Ohne Signatur könnte jemand im Netz Befehle und Antworten verändern, darum gibt es keine Stufe
	 * darunter. Die letzten beiden sind für smbclient vor 4.15, das „--client-protection“ nicht kennt.
	 */
	private const SCHUTZ = [
		'verschluesselt' => ['--client-protection=encrypt'],
		'signiert' => ['--client-protection=sign'],
		'alt_verschluesselt' => ['-e'],
		'alt_signiert' => ['--option=client signing=mandatory'],
	];

	/** @var key-of<self::SCHUTZ> gilt, solange dieses Objekt lebt */
	private string $schutz = 'verschluesselt';

	public function __construct(
		private IL10N $l,
		private string $ip,
		private string $freigabe,
		private string $arbeitsgruppe,
		private string $nutzer,
		#[\SensitiveParameter]
		private string $passwort,
	) {
	}

	/** Pfad des Programms oder null, wenn es fehlt oder PHP keine Programme starten darf */
	public static function programm(): ?string {
		if (!function_exists('proc_open')) {
			return null;
		}
		$pfad = getenv('PATH');
		foreach ([...self::ORTE, ...explode(':', is_string($pfad) ? $pfad : '')] as $ort) {
			if (str_starts_with($ort, '/') && @is_executable($ort . '/smbclient')) {
				return $ort . '/smbclient';
			}
		}
		return null;
	}

	/**
	 * @param string $befehle Befehle von smbclient, mit „;“ getrennt; Namen in Anführungszeichen (nur geprüfte Namen einsetzen)
	 * @param int $hoechstens so viele Bytes der Ausgabe genügen; danach wird smbclient beendet
	 * @param int $weg so viele Bytes am Anfang der Ausgabe werden verworfen
	 * @return array{daten: string, meldungen: string} Dateiinhalt („get … -“) und Bildschirmausgabe
	 * @throws ZielFehler nur, wenn smbclient nicht läuft oder hängt oder der Server nicht signiert; andere Fehler stehen in den Meldungen
	 */
	public function ausfuehren(string $befehle, #[\SensitiveParameter] string $eingabe = '', int $hoechstens = 0, int $weg = 0): array {
		while (true) {
			$aus = $this->einmal($befehle, $eingabe, $hoechstens, $weg);
			// Beides zeigt sich vor dem ersten Befehl: Es ist noch nichts übertragen
			$weiter = self::naechsterSchutz($this->schutz, $aus['meldungen']);
			if ($weiter === null) {
				return self::ohneSignatur($aus['meldungen']) ? throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The server does not sign the connection, so others in the network could change the data unnoticed. Often the server has accepted the sign-in only as a guest: Check user name and password. Otherwise turn on SMB signing on the server.')) : $aus;
			}
			$this->schutz = $weiter;
		}
	}

	/**
	 * Womit es weitergeht, wenn Server oder smbclient den Schutz nicht können; null: Daran lag es nicht.
	 *
	 * @param key-of<self::SCHUTZ> $schutz
	 * @return key-of<self::SCHUTZ>|null
	 */
	public static function naechsterSchutz(string $schutz, string $meldungen): ?string {
		$unbekannt = preg_match('/--client-protection\S*: unknown option/', $meldungen) === 1;
		$unverschluesselt = preg_match('/^Encryption required and /m', $meldungen) === 1;
		return match (true) {
			$unbekannt && $schutz === 'verschluesselt' => 'alt_verschluesselt',
			$unverschluesselt && $schutz === 'verschluesselt' => 'signiert',
			$unverschluesselt && $schutz === 'alt_verschluesselt' => 'alt_signiert',
			default => null,
		};
	}

	/** Der Server signiert nicht. Gäste haben keinen Schlüssel dafür; manche Geräte machen aus einem falschen Namen einen Gast. */
	public static function ohneSignatur(string $meldungen): bool {
		return preg_match('/signing is mandatory|due to (?:short|invalid) signature|failed to verify mechListMIC/i', $meldungen) === 1;
	}

	/**
	 * @return array{daten: string, meldungen: string}
	 * @throws ZielFehler
	 */
	private function einmal(string $befehle, #[\SensitiveParameter] string $eingabe, int $hoechstens, int $weg): array {
		$programm = self::programm() ?? throw new ZielFehler(ZielFehler::EINSTELLUNG, self::fehlt($this->l));
		$prozess = @proc_open(
			// „-E“: Meldungen auf die Fehlerausgabe, auf der Standardausgabe steht nur der Dateiinhalt. Keine smb.conf des Servers.
			[$programm, '//' . $this->ip . '/' . $this->freigabe, '-s', '/dev/null', '-E', '-t', (string)CurlFehler::LEERLAUF, ...self::SCHUTZ[$this->schutz],
				'--option=client min protocol=SMB2', '-A', '/dev/fd/3', '-c', $befehle],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'r']],
			$rohre,
			'/',
			['LC_ALL' => 'C.UTF-8', 'TZ' => 'UTC'],
		);
		if (!is_resource($prozess)) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, self::fehlt($this->l));
		}
		// Zugangsdaten über eine eigene Leitung: weder Prozessliste noch Datei
		@fwrite($rohre[3], 'username=' . $this->nutzer . "\npassword=" . $this->passwort . "\n"
			. ($this->arbeitsgruppe === '' ? '' : 'domain=' . $this->arbeitsgruppe . "\n"));
		fclose($rohre[3]);
		try {
			return $this->austauschen($rohre[0], $rohre[1], $rohre[2], $eingabe, $hoechstens, $weg);
		} finally {
			fclose($rohre[1]);
			fclose($rohre[2]);
			// Hat smbclient alles erledigt, ist es schon beendet
			proc_terminate($prozess, 9);
			proc_close($prozess);
		}
	}

	public static function fehlt(IL10N $l): string {
		return $l->t('This server lacks the program “smbclient”. Install the package “smbclient” or choose another kind of storage.');
	}

	/**
	 * @param resource $rein
	 * @param resource $raus
	 * @param resource $fehler
	 * @return array{daten: string, meldungen: string}
	 */
	private function austauschen($rein, $raus, $fehler, #[\SensitiveParameter] string $eingabe, int $hoechstens, int $weg): array {
		foreach ([$rein, $raus, $fehler] as $rohr) {
			stream_set_blocking($rohr, false);
		}
		$daten = '';
		$meldungen = '';
		$ab = 0;
		// hrtime statt time(): Eine verstellte Uhr darf keine Übertragung abbrechen
		$ende = hrtime(true) + CurlFehler::zeitgrenze(strlen($eingabe) + $hoechstens + $weg) * 1_000_000_000;
		$offen = ['raus' => $raus, 'fehler' => $fehler];
		if ($eingabe === '') {
			fclose($rein);
			$rein = null;
		}
		while ($offen !== []) {
			$lesbar = array_values($offen);
			$schreibbar = $rein === null ? [] : [$rein];
			$ausnahme = [];
			$bereit = @stream_select($lesbar, $schreibbar, $ausnahme, CurlFehler::LEERLAUF);
			if ($bereit === 0 || hrtime(true) > $ende) {
				throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server did not answer in time.'));
			}
			if ($rein !== null && $schreibbar !== []) {
				$n = @fwrite($rein, substr($eingabe, $ab, self::STUECK));
				// 0 oder false: smbclient ist weg; warum, steht in den Meldungen
				$ab += (int)$n;
				if ($n === false || $n === 0 || $ab >= strlen($eingabe)) {
					fclose($rein);
					$rein = null;
				}
			}
			foreach ($offen as $name => $rohr) {
				$stueck = (string)fread($rohr, self::STUECK);
				if ($name === 'fehler') {
					$meldungen .= $stueck;
				} elseif ($weg >= strlen($stueck)) {
					$weg -= strlen($stueck);
				} else {
					$daten .= $weg > 0 ? substr($stueck, $weg) : $stueck;
					$weg = 0;
				}
				if ($stueck === '' && feof($rohr)) {
					unset($offen[$name]);
				}
			}
			if (strlen($meldungen) > CurlFehler::MAX_LESEN || strlen($daten) > CurlFehler::MAX_LESEN && $hoechstens === 0) {
				throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The server sent an answer that cannot be read.'));
			}
			if ($hoechstens > 0 && strlen($daten) >= $hoechstens) {
				return ['daten' => substr($daten, 0, $hoechstens), 'meldungen' => $meldungen];
			}
		}
		return ['daten' => $daten, 'meldungen' => $meldungen];
	}
}
