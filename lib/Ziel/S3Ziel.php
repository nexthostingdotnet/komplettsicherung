<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** S3-kompatibler Speicher. Ein PUT ist dort unteilbar, Zwischennamen sind nicht nötig. */
final class S3Ziel implements Speicherziel {
	private const LEERE_SEITEN = 100;

	private string $basis;
	private string $host;
	private string $pfad;
	private string $praefix;
	private S3Signatur $signatur;

	/**
	 * @param string $endpunkt z. B. https://s3.example.com, ohne Bucket
	 * @param bool $pfadstil true: endpunkt/bucket/name, false: bucket.endpunkt/name
	 */
	public function __construct(
		private HttpVerbindung $http,
		private IL10N $l,
		string $endpunkt,
		string $region,
		string $bucket,
		string $ordner,
		string $schluesselId,
		#[\SensitiveParameter]
		private string $geheim,
		bool $pfadstil,
	) {
		$teile = parse_url($endpunkt);
		if (!is_array($teile) || !isset($teile['scheme'], $teile['host'])) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $l->t('The server address is not valid.'));
		}
		$this->host = ($pfadstil ? '' : $bucket . '.') . $teile['host'];
		$standard = $teile['scheme'] === 'https' ? 443 : 80;
		if (isset($teile['port']) && $teile['port'] !== $standard) {
			$this->host .= ':' . (string)$teile['port'];
		}
		$this->basis = $teile['scheme'] . '://' . $this->host;
		$this->pfad = rtrim($teile['path'] ?? '', '/') . ($pfadstil ? '/' . $bucket : '');
		$ordner = trim($ordner, '/');
		$this->praefix = $ordner === '' ? '' : $ordner . '/';
		$this->signatur = new S3Signatur($schluesselId, $geheim, $region);
	}

	#[\Override]
	public function schreiben(string $name, #[\SensitiveParameter] string $inhalt): void {
		$antwort = $this->anfrage('PUT', $this->schluessel($name), [], $inhalt);
		if (!$antwort->erfolg()) {
			throw $this->fehler($antwort);
		}
	}

	#[\Override]
	public function lesen(string $name): string {
		$antwort = $this->anfrage('GET', $this->schluessel($name), erwartet: CurlFehler::MAX_LESEN);
		if ($antwort->status !== 200) {
			throw $this->fehler($antwort);
		}
		return $antwort->inhalt;
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		return Teilstueck::lesen($ab, $laenge, fn (string $bereich): HttpAntwort => $this->bereich($name, $bereich, $laenge), $this->l);
	}

	#[\Override]
	public function groesse(string $name): ?int {
		$antwort = $this->anfrage('HEAD', $this->schluessel($name));
		if ($antwort->status === 404) {
			return null;
		}
		if (!$antwort->erfolg()) {
			// HEAD hat keinen Fehlertext. Derselbe Zugriff als GET nennt den Grund (gesperrt, falscher Schlüssel, …).
			$grund = $this->anfrage('GET', $this->schluessel($name), kopf: ['range' => 'bytes=0-0']);
			throw $this->fehler($grund->erfolg() ? $antwort : $grund);
		}
		return Teilstueck::groesse($antwort, fn (string $bereich): HttpAntwort => $this->bereich($name, $bereich, 1), $this->l);
	}

	#[\Override]
	public function auflisten(string $ordner): \Generator {
		$ordner = Zielname::ordner($ordner);
		$praefix = $this->praefix . ($ordner === '' ? '' : $ordner . '/');
		$weiter = '';
		$leer = 0;
		do {
			$abfrage = ['list-type' => '2', 'encoding-type' => 'url', 'max-keys' => '1000', 'prefix' => $praefix];
			if ($weiter !== '') {
				$abfrage['continuation-token'] = $weiter;
			}
			$antwort = $this->anfrage('GET', '', $abfrage);
			if ($antwort->status !== 200) {
				throw $this->fehler($antwort);
			}
			$xml = Xml::lesen($antwort->inhalt);
			if ($xml === null || $xml->getName() !== 'ListBucketResult') {
				throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The server sent an answer that cannot be read.'));
			}
			$kodiert = (string)$xml->EncodingType === 'url';
			// Einzelne leere Seiten sind erlaubt; ohne Ende hielten sie den Lauf für immer fest
			$leer = count($xml->Contents) === 0 ? $leer + 1 : 0;
			if ($leer > self::LEERE_SEITEN) {
				throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The file list of the server is incomplete.'));
			}
			foreach ($xml->Contents as $eintrag) {
				$schluessel = (string)$eintrag->Key;
				if ($kodiert) {
					$schluessel = urldecode($schluessel);
				}
				if (!str_starts_with($schluessel, $this->praefix)) {
					continue;
				}
				$name = substr($schluessel, strlen($this->praefix));
				if (Zielname::gueltig($name) && !Zielname::istRest($name)) {
					yield $name => (int)(string)$eintrag->Size;
				}
			}
			$vorher = $weiter;
			$weiter = (string)$xml->IsTruncated === 'true' ? (string)$xml->NextContinuationToken : '';
			// Eine abgeschnittene Liste ohne Fortsetzung sähe aus wie fehlende Dateien: lieber ein Fehler.
			if ((string)$xml->IsTruncated === 'true' && ($weiter === '' || $weiter === $vorher)) {
				throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The file list of the server is incomplete.'));
			}
		} while ($weiter !== '');
	}

	#[\Override]
	public function loeschen(string $name): void {
		$antwort = $this->anfrage('DELETE', $this->schluessel($name));
		if (!$antwort->erfolg() && !($antwort->status === 404 && $this->fehlercode($antwort) !== 'NoSuchBucket')) {
			throw $this->fehler($antwort);
		}
	}

	#[\Override]
	public function platz(): array {
		return ['belegt' => null, 'gesamt' => null];
	}

	#[\Override]
	public function schliessen(): void {
	}

	private function bereich(string $name, string $bereich, int $laenge): HttpAntwort {
		$antwort = $this->anfrage('GET', $this->schluessel($name), kopf: ['range' => $bereich], erwartet: $laenge);
		if (!in_array($antwort->status, [200, 206, 416], true)) {
			throw $this->fehler($antwort);
		}
		return $antwort;
	}

	private function schluessel(string $name): string {
		Zielname::pruefen($name);
		return '/' . $this->praefix . $name;
	}

	/**
	 * @param array<string, string> $abfrage
	 * @param array<string, string> $kopf
	 */
	private function anfrage(string $methode, string $schluessel, array $abfrage = [], #[\SensitiveParameter] string $inhalt = '', array $kopf = [], int $erwartet = 1048576): HttpAntwort {
		$pruefsumme = hash('sha256', $inhalt);
		$pfad = S3Signatur::pfad($this->pfad . $schluessel);
		if ($pfad === '') {
			$pfad = '/';
		}
		$kopf['host'] = $this->host;
		$kopf['x-amz-content-sha256'] = $pruefsumme;
		$kopf = $this->signatur->kopf($methode, $pfad, $abfrage, $kopf, $pruefsumme, time());
		$url = $this->basis . $pfad . ($abfrage === [] ? '' : '?' . S3Signatur::abfrage($abfrage));
		return $this->http->senden($methode, $url, $kopf, $inhalt, $erwartet);
	}

	private function fehlercode(HttpAntwort $antwort): string {
		$xml = Xml::lesen($antwort->inhalt);
		return $xml === null ? '' : (string)$xml->Code;
	}

	private function fehler(HttpAntwort $antwort): ZielFehler {
		$xml = Xml::lesen($antwort->inhalt);
		$s3 = $xml === null ? '' : (string)$xml->Code;
		$meldung = $xml === null ? '' : (string)$xml->Message;
		$text = Servertext::saeubern(trim('HTTP ' . (string)$antwort->status . ' ' . $s3 . ': ' . $meldung, ' :'), [$this->geheim]);
		if ($antwort->status >= 300 && $antwort->status < 400 && $s3 === '') {
			return $this->http->umleitung($antwort);
		}
		if ($s3 === 'PermanentRedirect' || $s3 === 'TemporaryRedirect' || $s3 === 'AuthorizationHeaderMalformed') {
			$region = $xml === null ? '' : (string)$xml->Region;
			return new ZielFehler(ZielFehler::EINSTELLUNG, $region !== ''
				? $this->l->t('The server expects the region “%1$s”.', [Servertext::saeubern($region)])
				: $text);
		}
		$code = match ($s3) {
			'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'ExpiredToken', 'InvalidSecurity' => ZielFehler::ANMELDUNG,
			'QuotaExceeded', 'XMinioAdminBucketQuotaExceeded', 'XMinioStorageFull', 'InsufficientStorage', 'InsufficientCapacity' => ZielFehler::VOLL,
			'EntityTooLarge', 'NoSuchBucket', 'InvalidBucketName', 'RequestTimeTooSkewed' => ZielFehler::EINSTELLUNG,
			'AccountProblem', 'AllAccessDisabled', 'UserSuspended', 'NotSignedUp' => ZielFehler::GESPERRT,
			'AccessDenied', 'InvalidObjectState', 'MethodNotAllowed' => self::verweigert($meldung),
			'NoSuchKey' => ZielFehler::FEHLT,
			'SlowDown', 'TooManyRequests', 'RequestLimitExceeded', 'BandwidthLimitExceeded' => ZielFehler::DROSSELUNG,
			'RequestTimeout' => ZielFehler::VERBINDUNG,
			default => HttpFehler::code($antwort->status, $meldung),
		};
		if ($s3 === 'RequestTimeTooSkewed') {
			$text = $this->l->t('The clock of this server is wrong.') . ' ' . $text;
		}
		return new ZielFehler($code, $text);
	}

	/**
	 * „AccessDenied“ heißt je nach Anbieter: kein Recht, falscher Schlüssel (Garage), Speicher gesperrt oder voll. Unterscheiden lässt sich das nur am Text;
	 * unser Speicher nennt bei offener Zahlung und nach Vertragsende den Grund.
	 *
	 * @return ZielFehler::GESPERRT|ZielFehler::VOLL|ZielFehler::ANMELDUNG|ZielFehler::RECHTE
	 */
	private static function verweigert(string $meldung): string {
		return match (true) {
			preg_match('/ist gesperrt|speicher ist nicht verfügbar|suspended|payment|overdue/iu', $meldung) === 1 => ZielFehler::GESPERRT,
			Servertext::klingtVoll($meldung) => ZielFehler::VOLL,
			preg_match('/invalid signature|no such key/i', $meldung) === 1 => ZielFehler::ANMELDUNG,
			default => ZielFehler::RECHTE,
		};
	}
}
