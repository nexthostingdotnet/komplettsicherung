<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Prüft und bereinigt die Eingaben des Admins nach der Feldbeschreibung in Zielarten.
 *
 * @psalm-import-type Feld from Zielarten
 * @psalm-api
 */
final class Eingabepruefung {
	/** @var array<string, string> */
	private array $fehler = [];
	/** @var array<string, string|int|bool> */
	private array $werte = [];
	/** @var array<string, string> */
	private array $geheim = [];

	public function __construct(
		private Zielarten $arten,
		private Ordnerpruefung $ordner,
		private IL10N $l,
	) {
	}

	/**
	 * @param array<array-key, mixed> $eingaben unbekannte Felder werden übergangen
	 * @param array<string, string> $vorhanden gespeicherte Geheimnisse, die ein leeres Feld behält
	 * @return array{werte: array<string, string|int|bool>, geheim: array<string, string>}
	 * @throws ZielFehler EingabeFehler mit Meldungen je Feld
	 */
	public function pruefen(string $art, #[\SensitiveParameter] array $eingaben, #[\SensitiveParameter] array $vorhanden): array {
		$this->fehler = [];
		$this->werte = [];
		$this->geheim = [];
		foreach ($this->arten->felder($art) as $feld) {
			if ($this->gilt($feld)) {
				$this->feld($feld, $eingaben[$feld['name']] ?? null, $vorhanden[$feld['name']] ?? '');
			}
		}
		$this->zusammenhang($art);
		$this->abbrechen();
		return ['werte' => $this->werte, 'geheim' => $this->geheim];
	}

	/** @throws EingabeFehler */
	private function abbrechen(): void {
		if ($this->fehler !== []) {
			throw new EingabeFehler($this->fehler);
		}
	}

	/**
	 * Felder wie das Kennwort gehören nur zu einer bestimmten Auswahl; sie steht in der Beschreibung immer davor.
	 *
	 * @param Feld $feld
	 */
	private function gilt(array $feld): bool {
		$wenn = $feld['nur_wenn'];
		return $wenn === null || ($this->werte[$wenn['feld']] ?? null) === $wenn['wert'];
	}

	/** @param Feld $feld */
	private function feld(array $feld, #[\SensitiveParameter] mixed $wert, #[\SensitiveParameter] string $vorhanden): void {
		$name = $feld['name'];
		if ($feld['typ'] === 'schalter') {
			$this->werte[$name] = is_bool($wert) ? $wert : ($wert === null ? (bool)$feld['vorgabe'] : in_array($wert, [1, '1', 'true'], true));
			return;
		}
		// Fehlt das Feld ganz, gilt die Vorgabe; ein leer abgeschicktes Feld bleibt leer
		$text = is_string($wert) || is_int($wert) ? (string)$wert : (string)$feld['vorgabe'];
		if ($feld['typ'] === 'geheim' || $feld['typ'] === 'geheim_mehrzeilig') {
			$this->geheimnis($feld, $text, $vorhanden);
			return;
		}
		$text = trim($text);
		if ($text === '') {
			if ($feld['pflicht']) {
				$this->fehler[$name] = $this->l->t('Fill in this field.');
			} else {
				$this->werte[$name] = '';
			}
			return;
		}
		if (self::steuerzeichen($text) || strlen($text) > 2000) {
			$this->fehler[$name] = $this->l->t('This value contains characters that are not allowed.');
			return;
		}
		if ($feld['typ'] === 'zahl') {
			if (!ctype_digit($text) || (int)$text < 1 || (int)$text > 65535) {
				$this->fehler[$name] = $this->l->t('Enter a number between 1 and 65535.');
				return;
			}
			$this->werte[$name] = (int)$text;
			return;
		}
		if ($feld['typ'] === 'auswahl' && !in_array($text, array_column($feld['optionen'], 'wert'), true)) {
			$this->fehler[$name] = $this->l->t('Choose one of the options.');
			return;
		}
		$this->werte[$name] = $text;
	}

	/** @param Feld $feld */
	private function geheimnis(array $feld, #[\SensitiveParameter] string $text, #[\SensitiveParameter] string $vorhanden): void {
		$name = $feld['name'];
		if ($text === '') {
			$text = $vorhanden;
		}
		if ($text === '') {
			if ($feld['pflicht']) {
				$this->fehler[$name] = $this->l->t('Fill in this field.');
			}
			return;
		}
		// Ein Zeilenumbruch im Passwort könnte bei FTP und smbclient weitere Befehle einschleusen
		if (strlen($text) > 20000 || ($feld['typ'] === 'geheim' && self::steuerzeichen($text))) {
			$this->fehler[$name] = $this->l->t('This value contains characters that are not allowed.');
			return;
		}
		$this->geheim[$name] = $text;
	}

	private function zusammenhang(string $art): void {
		$this->adresse($art === Zielarten::S3 ? 'endpunkt' : 'adresse');
		$server = $this->text('server');
		if ($server !== '' && !Serveradresse::hostGueltig(trim($server, '[]'))) {
			$this->fehler['server'] = $this->l->t('Enter only the server name or IP address.');
		} elseif ($server !== '') {
			$this->werte['server'] = trim($server, '[]');
		}
		$ordner = $this->text('ordner');
		if ($ordner !== '') {
			$ordner = $this->ordnername($ordner, $art === Zielarten::SFTP || $art === Zielarten::FTP);
			if ($ordner === null) {
				$this->fehler['ordner'] = $this->l->t('This folder name is not allowed.');
			} else {
				$this->werte['ordner'] = $ordner;
			}
		}
		$bucket = $this->text('bucket');
		if ($bucket !== '' && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{1,253}\z/', $bucket) !== 1) {
			$this->fehler['bucket'] = $this->l->t('This is not a valid bucket name.');
		}
		foreach (['region', 'schluessel_id'] as $name) {
			if (preg_match('~\A[\x21-\x7e]*\z~', $this->text($name)) !== 1 || strpbrk($this->text($name), '/,') !== false) {
				$this->fehler[$name] = $this->l->t('This value contains characters that are not allowed.');
			}
		}
		if ($art === Zielarten::FTP && $this->text('verschluesselung') === FtpZiel::TLS_KEINE && ($this->werte['ohne_tls'] ?? false) !== true) {
			$this->fehler['ohne_tls'] = $this->l->t('Confirm that the connection may be unencrypted, or choose FTPS.');
		}
		$freigabe = $this->text('freigabe');
		if ($freigabe !== '' && preg_match('~[\\\\/:*?"<>|]~', $freigabe) === 1) {
			$this->fehler['freigabe'] = $this->l->t('Enter only the name of the share, without server and folder.');
		}
		$host = $this->text('host_schluessel');
		if ($host !== '') {
			$schluessel = HostSchluessel::lesen($host);
			if ($schluessel === null) {
				$this->fehler['host_schluessel'] = $this->l->t('This is not a valid host key.');
			} else {
				$this->werte['host_schluessel'] = $schluessel->text();
			}
		}
		$pfad = $this->text('pfad');
		if ($pfad !== '') {
			try {
				$this->werte['pfad'] = $this->ordner->pruefen($pfad);
			} catch (ZielFehler $e) {
				$this->fehler['pfad'] = $e->serverText();
			}
		}
	}

	private function adresse(string $name): void {
		$text = $this->text($name);
		if ($text === '') {
			return;
		}
		if (!str_contains($text, '://')) {
			$text = 'https://' . $text;
		}
		$teile = parse_url($text);
		$schema = is_array($teile) ? strtolower($teile['scheme'] ?? '') : '';
		if (!is_array($teile) || !in_array($schema, ['http', 'https'], true) || !Serveradresse::hostGueltig(trim($teile['host'] ?? '', '[]'))) {
			$this->fehler[$name] = $this->l->t('Enter an address that starts with https://');
			return;
		}
		if (isset($teile['user']) || isset($teile['pass']) || isset($teile['query']) || isset($teile['fragment'])) {
			$this->fehler[$name] = $this->l->t('Enter the address without user name, password or additions after “?”.');
			return;
		}
		if ($schema === 'http' && ($this->werte['ohne_tls'] ?? false) !== true) {
			$this->fehler[$name] = $this->l->t('This address is not encrypted. Use https:// or allow a connection without encryption.');
			return;
		}
		$pfad = rtrim(rawurldecode($teile['path'] ?? ''), '/');
		if (self::steuerzeichen($pfad) || in_array('..', explode('/', $pfad), true)) {
			$this->fehler[$name] = $this->l->t('This value contains characters that are not allowed.');
			return;
		}
		$this->werte[$name] = $schema . '://' . strtolower($teile['host'] ?? '') . (isset($teile['port']) ? ':' . (string)$teile['port'] : '') . $pfad;
	}

	private function ordnername(string $ordner, bool $absolutErlaubt): ?string {
		$absolut = str_starts_with($ordner, '/');
		$teile = array_values(array_filter(explode('/', $ordner), static fn (string $t): bool => $t !== ''));
		foreach ($teile as $teil) {
			if ($teil === '.' || $teil === '..' || strlen($teil) > 200 || $teil !== trim($teil) || preg_match('/[\\\\:*?"<>|;]/', $teil) === 1) {
				return null;
			}
		}
		return ($absolut && $absolutErlaubt ? '/' : '') . implode('/', $teile);
	}

	private function text(string $name): string {
		$wert = $this->werte[$name] ?? '';
		return is_string($wert) ? $wert : '';
	}

	/** Steuerzeichen oder kaputtes UTF-8 */
	private static function steuerzeichen(#[\SensitiveParameter] string $text): bool {
		return preg_match('/\A[^\p{Cc}]*\z/u', $text) !== 1;
	}
}
