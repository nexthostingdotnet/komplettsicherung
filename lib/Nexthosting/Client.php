<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\Http\Client\IClientService;

/**
 * HTTP zu nexthosting.net, nur die Endpunkte der Schnittstelle. Keine Weiterleitungen, keine Cookies, kurze Zeitgrenzen, Antwort
 * höchstens 32 KB. Wird nur nach einem Klick des Admins gerufen oder solange eine Verbindung besteht.
 *
 * @psalm-api
 */
class Client {
	private const MAX_ANTWORT = 32768;
	/** Sekunden; beim Abholen und Erneuern legt der Speicher erst Bereich und Schlüssel an */
	private const ZEIT = ['anfrage' => 15, 'abholen' => 40, 'stand' => 15, 'erneuern' => 40, 'trennen' => 10];

	public function __construct(
		private IClientService $clients,
		private Basis $basis,
	) {
	}

	/**
	 * @param 'anfrage'|'abholen'|'stand'|'erneuern'|'trennen' $weg
	 * @param array<string, string|int> $felder
	 * @return array<array-key, mixed> Antwort mit ok = true
	 * @throws NexthostingFehler
	 */
	public function rufen(string $weg, #[\SensitiveParameter] array $felder = [], #[\SensitiveParameter] string $token = ''): array {
		$optionen = [
			'headers' => ['Accept' => 'application/json', 'Accept-Encoding' => 'identity', 'User-Agent' => 'Nextcloud Complete Backup']
				+ ($weg === 'stand' ? [] : ['Content-Type' => 'application/json'])
				+ ($token === '' ? [] : ['Authorization' => 'Bearer ' . $token]),
			'http_errors' => false,
			'allow_redirects' => false,
			'decode_content' => false,
			'connect_timeout' => 5,
			'timeout' => self::ZEIT[$weg],
			'curl' => [
				CURLOPT_MAXFILESIZE => self::MAX_ANTWORT,
				CURLOPT_NOPROGRESS => false,
				// CURLOPT_MAXFILESIZE greift nur bei angekündigter Länge
				CURLOPT_PROGRESSFUNCTION => static fn (mixed $_curl, int|float $_ganz, int|float $da): int => $da > self::MAX_ANTWORT ? 1 : 0,
			],
		];
		if ($this->basis->test()) {
			$optionen['nextcloud'] = ['allow_local_address' => true];
		}
		if ($weg !== 'stand') {
			$optionen['body'] = $felder === [] ? '' : json_encode($felder, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		}
		try {
			$antwort = $this->clients->newClient()->request($weg === 'stand' ? 'GET' : 'POST', $this->basis->adresse() . '/nextcloud-sicherung/' . $weg, $optionen);
			$status = $antwort->getStatusCode();
			$warten = self::warten($antwort->getHeader('Retry-After'));
			$text = $antwort->getBody();
			if (is_resource($text)) {
				$text = stream_get_contents($text, self::MAX_ANTWORT + 1);
			}
		} catch (\Throwable $e) {
			$nr = preg_match('/cURL error (\d+)/', $e->getMessage(), $t) === 1 ? (int)$t[1] : 0;
			// 42 und 63: von uns abgebrochen, weil die Antwort zu groß ist
			throw $nr === 42 || $nr === 63
				? new NexthostingFehler(NexthostingFehler::INTERN, 300, 'antwort_zu_gross')
				: new NexthostingFehler(NexthostingFehler::NICHT_ERREICHBAR, 60, $nr > 0 ? 'curl_' . (string)$nr : 'verbindung');
		}
		return self::auswerten($status, is_string($text) ? $text : '', $warten);
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws NexthostingFehler
	 */
	private static function auswerten(int $status, #[\SensitiveParameter] string $text, ?int $warten): array {
		$technik = 'http_' . (string)$status;
		if (strlen($text) > self::MAX_ANTWORT) {
			throw new NexthostingFehler(NexthostingFehler::INTERN, 300, 'antwort_zu_gross');
		}
		/** @var mixed $daten */
		$daten = json_decode($text, true, 8);
		if (($status === 200 || $status === 201) && is_array($daten) && ($daten['ok'] ?? null) === true) {
			return $daten;
		}
		if ($status === 429) {
			// Die Bremse vor der Anwendung antwortet ohne unser JSON
			throw new NexthostingFehler(NexthostingFehler::ZU_OFT, $warten ?? 600, $technik);
		}
		$code = is_array($daten) && ($daten['ok'] ?? null) === false ? Feld::text($daten, 'fehler', '/\A[a-z_]{1,40}\z/') : null;
		if ($status < 400 || $code === null || !in_array($code, NexthostingFehler::VOM_SERVER, true)
			// „Neu verbinden“ nur, wenn Status und Code zusammenpassen: Ein Proxy davor darf keine Verbindung beenden
			|| ($code === NexthostingFehler::TOKEN_UNGUELTIG && $status !== 401) || ($code === NexthostingFehler::GETRENNT && $status !== 410)) {
			throw new NexthostingFehler(NexthostingFehler::INTERN, $warten ?? 300, $technik . ($code === null ? '_ohne_code' : ''));
		}
		$voreinstellung = match ($code) {
			NexthostingFehler::ZU_OFT => 600,
			NexthostingFehler::SPEICHER_NICHT_ERREICHBAR => 30,
			NexthostingFehler::AUSGESCHALTET, NexthostingFehler::INTERN => 300,
			default => null,
		};
		throw new NexthostingFehler($code, $voreinstellung === null ? null : ($warten ?? $voreinstellung), $technik);
	}

	/** Retry-After als Sekunden oder Datum, begrenzt auf einen Tag */
	private static function warten(string $kopf): ?int {
		$kopf = trim($kopf);
		if ($kopf === '') {
			return null;
		}
		$sekunden = preg_match('/\A\d{1,9}\z/', $kopf) === 1 ? (int)$kopf : null;
		if ($sekunden === null) {
			$zeit = strtotime($kopf);
			$sekunden = $zeit === false ? null : $zeit - time();
		}
		return $sekunden === null ? null : max(1, min(86400, $sekunden));
	}
}
