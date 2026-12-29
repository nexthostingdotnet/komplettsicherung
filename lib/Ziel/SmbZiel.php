<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** Windows-Freigabe über das Programm smbclient, siehe Smbclient. SMB 2 und neuer. */
final class SmbZiel extends Baumziel {
	private ?Smbclient $client = null;

	public function __construct(
		private Serveradresse $adresse,
		private IL10N $l,
		private string $server,
		private string $name,
		private bool $eigenesNetz,
		private string $arbeitsgruppe,
		private string $nutzer,
		#[\SensitiveParameter]
		private string $passwort,
		string $ordner,
	) {
		parent::__construct(trim($ordner, '/'));
	}

	#[\Override]
	public function lesen(string $name): string {
		$pfad = $this->geprueft($name);
		$aus = $this->befehl('get ' . self::q($pfad) . ' -', hoechstens: CurlFehler::MAX_LESEN + 1);
		if (strlen($aus['daten']) > CurlFehler::MAX_LESEN) {
			throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The file is larger than allowed.'));
		}
		// „getting file \x of size 123 as -“
		if (preg_match('/ of size (\d+) as - /', $aus['meldungen'], $t) !== 1 || (int)$t[1] !== strlen($aus['daten'])) {
			throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The connection to the server was interrupted.'));
		}
		return $aus['daten'];
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$pfad = $this->geprueft($name);
		if ($laenge <= 0) {
			return '';
		}
		// smbclient kann nicht springen: von vorn lesen, verwerfen und nach dem Teil aufhören
		return Teilstueck::pruefen($this->befehl('get ' . self::q($pfad) . ' -', hoechstens: $laenge, weg: $ab)['daten'], $laenge, $this->l);
	}

	#[\Override]
	public function groesse(string $name): ?int {
		$eintrag = $this->eintrag($this->geprueft($name));
		return $eintrag === null || $eintrag['ordner'] ? null : $eintrag['groesse'];
	}

	#[\Override]
	public function platz(): array {
		$platz = SmbListe::platz($this->liste('*'));
		return $platz === null ? ['belegt' => null, 'gesamt' => null] : ['belegt' => $platz['gesamt'] - $platz['frei'], 'gesamt' => $platz['gesamt']];
	}

	#[\Override]
	public function schliessen(): void {
	}

	#[\Override]
	protected function eintraege(string $ordner): iterable {
		try {
			return SmbListe::lesen($this->liste($ordner === '' ? '*' : $ordner . '/*'));
		} catch (ZielFehler $e) {
			return $e->getMessage() === ZielFehler::FEHLT ? [] : throw $e;
		}
	}

	#[\Override]
	protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		$this->befehl('put - ' . self::q($pfad), $inhalt);
		// Ein Abbruch sieht für smbclient aus wie das Ende der Datei: Erst die Größe am Ziel zählt. Nach „put -“ führt smbclient
		// keine weiteren Befehle aus, darum eine eigene Abfrage
		if (($this->eintrag($pfad)['groesse'] ?? -1) !== strlen($inhalt)) {
			throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The server did not store the file completely.'));
		}
	}

	#[\Override]
	protected function umbenennen(string $von, string $nach): void {
		// „-f“ ersetzt eine vorhandene Datei in einem Schritt
		$this->befehl('rename ' . self::q($von) . ' ' . self::q($nach) . ' -f');
	}

	#[\Override]
	protected function entfernen(string $pfad): void {
		try {
			$this->befehl('del ' . self::q($pfad));
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::FEHLT) {
				throw $e;
			}
		}
	}

	#[\Override]
	protected function ordnerDa(string $ordner): bool {
		return $this->eintrag($ordner)['ordner'] ?? false;
	}

	#[\Override]
	protected function ordnerAnlegen(string $ordner): void {
		$this->befehl('mkdir ' . self::q($ordner));
	}

	/** @return array{name: string, ordner: bool, groesse: int, zeit: ?int}|null null: gibt es nicht */
	private function eintrag(string $pfad): ?array {
		try {
			return SmbListe::lesen($this->liste($pfad))[0] ?? null;
		} catch (ZielFehler $e) {
			return $e->getMessage() === ZielFehler::FEHLT ? null : throw $e;
		}
	}

	/** @throws ZielFehler */
	private function liste(string $muster): string {
		$text = $this->befehl('ls ' . self::q($muster))['meldungen'];
		// Eine abgebrochene Liste sähe aus wie fehlende Dateien
		return SmbListe::platz($text) !== null ? $text : throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The file list of the server is incomplete.'));
	}

	/**
	 * @return array{daten: string, meldungen: string}
	 * @throws ZielFehler
	 */
	private function befehl(string $befehl, #[\SensitiveParameter] string $eingabe = '', int $hoechstens = 0, int $weg = 0): array {
		$this->client ??= new Smbclient($this->l, $this->adresse->pruefen($this->server, $this->eigenesNetz), $this->name, $this->arbeitsgruppe, $this->nutzer, $this->passwort);
		$aus = $this->client->ausfuehren($befehl, $eingabe, $hoechstens, $weg);
		$zeile = preg_match('/^.*(?:NT_STATUS_|do_connect: |protocol negotiation failed).*$/m', $aus['meldungen'], $t) === 1 ? $t[0] : '';
		return $zeile === '' ? $aus : throw $this->fehler($zeile);
	}

	private function fehler(string $zeile): ZielFehler {
		$text = Servertext::saeubern($zeile, [$this->passwort]);
		$status = preg_match('/NT_STATUS_([A-Z0-9_]+)/', $zeile, $t) === 1 ? $t[1] : '';
		$anmeldung = str_contains($zeile, 'session setup failed');
		return match (true) {
			$anmeldung, in_array($status, ['LOGON_FAILURE', 'WRONG_PASSWORD', 'NO_SUCH_USER', 'PASSWORD_EXPIRED', 'PASSWORD_MUST_CHANGE'], true),
			str_starts_with($status, 'ACCOUNT_') => new ZielFehler(ZielFehler::ANMELDUNG, $text),
			in_array($status, ['DISK_FULL', 'QUOTA_EXCEEDED', 'DISK_QUOTA_EXCEEDED'], true) => new ZielFehler(ZielFehler::VOLL, $text),
			$status === 'BAD_NETWORK_NAME' => new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('There is no share with this name on the server.')),
			in_array($status, ['ACCESS_DENIED', 'NETWORK_ACCESS_DENIED', 'MEDIA_WRITE_PROTECTED', 'CANNOT_DELETE'], true) => new ZielFehler(ZielFehler::RECHTE, $text),
			in_array($status, ['OBJECT_NAME_NOT_FOUND', 'OBJECT_PATH_NOT_FOUND', 'NO_SUCH_FILE', 'NOT_FOUND'], true) => new ZielFehler(ZielFehler::FEHLT, $text),
			$status === 'INSUFFICIENT_RESOURCES', $status === 'REQUEST_NOT_ACCEPTED' => new ZielFehler(ZielFehler::DROSSELUNG, $text),
			$status === '', str_contains($zeile, 'do_connect: '), str_contains($zeile, 'negotiation failed'),
			preg_match('/^(CONNECTION_|IO_TIMEOUT|HOST_|NETWORK_|PIPE_|USER_SESSION_DELETED|INVALID_NETWORK_RESPONSE|END_OF_FILE)/', $status) === 1
				=> new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server does not accept the connection.') . ' ' . $text),
			default => new ZielFehler(ZielFehler::SERVER, $text),
		};
	}

	/** Pfad für smbclient. Anführungszeichen, „;“ und „\“ lassen Eingabepruefung und Zielname nicht durch. */
	private static function q(string $pfad): string {
		return '"' . str_replace('/', '\\', $pfad) . '"';
	}
}
