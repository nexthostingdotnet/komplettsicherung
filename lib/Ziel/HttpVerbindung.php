<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use OCP\IL10N;

/**
 * HTTP-Anfragen an S3 und WebDAV über Nextclouds HTTP-Dienst (Proxy, Zertifikate und Netzschutz des Servers gelten).
 * Umleitungen werden nie verfolgt: Zugangsdaten gehen so nur an den eingestellten Rechner.
 * Ausnahmen des HTTP-Dienstes werden nicht angehängt, in ihren Aufrufdaten stehen die Kopfzeilen mit den Zugangsdaten.
 */
final class HttpVerbindung {
	/** So lange gilt eine geprüfte Adresse; manche Anbieter wechseln sie laufend */
	private const GILT = 300;
	/** Mit dieser Adresse kommt keine Verbindung zustande */
	private const NIRGENDWO = '255.255.255.255';

	/** @var array<string, array{ips: list<string>, bis: int}> Rechner => geprüfte Adressen, leer = hier nicht auflösbar */
	private array $adressen = [];
	/** ein Client für alles: So bleibt die Verbindung offen, und nicht jede Anfrage handelt TLS neu aus */
	private ?IClient $client = null;

	public function __construct(
		private IClientService $clients,
		private Serveradresse $adresse,
		private IL10N $l,
		private bool $eigenesNetz,
	) {
	}

	/**
	 * @param array<string, string> $kopf
	 * @param int $erwartet erwartete Größe der Antwort, für die Zeitgrenze
	 * @throws ZielFehler nur, wenn keine Antwort kam; Fehlerantworten des Servers kommen als HttpAntwort zurück
	 */
	public function senden(string $methode, string $url, #[\SensitiveParameter] array $kopf, #[\SensitiveParameter] string $inhalt = '', int $erwartet = 1048576): HttpAntwort {
		[$host, $pins] = $this->netzPruefen($url);
		$optionen = [
			'headers' => $kopf + ['Accept-Encoding' => 'identity', 'User-Agent' => 'Nextcloud Complete Backup'],
			'http_errors' => false,
			'allow_redirects' => false,
			'decode_content' => false,
			// HTTP/1.1: „Expect: 100-continue“ erspart das Senden von 16 MiB, wenn der Server ohnehin ablehnt
			'version' => '1.1',
			'connect_timeout' => CurlFehler::VERBINDEN,
			'timeout' => CurlFehler::zeitgrenze(max(strlen($inhalt), $erwartet)),
			'curl' => [
				CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
				CURLOPT_LOW_SPEED_LIMIT => 1024,
				CURLOPT_LOW_SPEED_TIME => CurlFehler::LEERLAUF,
			] + CurlFehler::grenze(CurlFehler::MAX_LESEN) + ($pins === [] ? [] : [CURLOPT_RESOLVE => $pins]),
			'nextcloud' => ['allow_local_address' => $this->eigenesNetz],
		];
		if ($inhalt !== '') {
			$optionen['body'] = $inhalt;
		}
		try {
			$this->client ??= $this->clients->newClient();
			$antwort = $this->client->request($methode, $url, $optionen);
			$text = $antwort->getBody();
			if (is_resource($text)) {
				$text = stream_get_contents($text);
			}
			return new HttpAntwort($antwort->getStatusCode(), is_string($text) ? $text : '', $antwort->getHeader(...));
		} catch (LocalServerException) {
			if (($this->adressen[$host]['ips'] ?? []) === []) {
				unset($this->adressen[$host]);
				throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server name could not be resolved.'));
			}
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('This address is in your own network. Turn on “Storage is in my own network” if that is intended.'));
		} catch (\Throwable $e) {
			$nr = preg_match('/cURL error (\d+)/', $e->getMessage(), $t) === 1 ? (int)$t[1] : 0;
			$grund = preg_match('/cURL error \d+: (.*?)(?: \(see http|$)/s', $e->getMessage(), $t) === 1 ? $t[1] : '';
			$fehler = CurlFehler::zuZielFehler($nr, $grund, $this->l);
			if ($fehler->getMessage() === ZielFehler::VERBINDUNG) {
				$unbekannt = ($this->adressen[$host]['ips'] ?? []) === [];
				unset($this->adressen[$host]);
				if ($unbekannt && $nr === CURLE_COULDNT_CONNECT) {
					throw new ZielFehler(ZielFehler::VERBINDUNG, $this->l->t('The server name could not be resolved.'));
				}
			}
			throw $fehler;
		}
	}

	/** Meldung für Umleitungen: nennt nur den Rechner, nicht die ganze Adresse (sie kann Schlüssel enthalten). */
	public function umleitung(HttpAntwort $antwort): ZielFehler {
		$host = parse_url($antwort->kopf('Location'), PHP_URL_HOST);
		return new ZielFehler(ZielFehler::EINSTELLUNG, is_string($host)
			? $this->l->t('The server redirects to another address (%1$s). Enter the final address.', [Servertext::saeubern($host)])
			: $this->l->t('The server redirects to another address. Enter the final address.'));
	}

	/**
	 * Eigene Prüfung zusätzlich zu Nextclouds Netzschutz: Der lässt private Adressen auch durch, wenn der Server sie allgemein
	 * erlaubt (allow_local_remote_servers), und sperrt mit eingeschaltetem Schalter gar nichts mehr.
	 *
	 * curl bekommt die geprüften Adressen fest vorgegeben. Löste es den Namen selbst noch einmal auf, könnte der Eintrag dazwischen auf eine
	 * interne Adresse umspringen. Hinter einem Proxy löst nur der Proxy auf, curl beachtet die Vorgabe dann nicht.
	 *
	 * @return array{string, list<string>} Rechner und Vorgabe für CURLOPT_RESOLVE
	 */
	private function netzPruefen(string $url): array {
		$teile = parse_url($url);
		$host = is_array($teile) ? $teile['host'] ?? '' : '';
		if ($host === '') {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, $this->l->t('The server address is not valid.'));
		}
		$jetzt = (int)(hrtime(true) / 1_000_000_000);
		if (($this->adressen[$host]['bis'] ?? 0) <= $jetzt) {
			try {
				$ips = $this->adresse->alle($host, $this->eigenesNetz);
			} catch (ZielFehler $e) {
				if ($e->getMessage() !== ZielFehler::VERBINDUNG) {
					throw $e;
				}
				// Hier nicht auflösbar: Ein Proxy kann es vielleicht. Ohne Proxy darf curl es aber nicht doch noch selbst schaffen
				$ips = [];
			}
			$this->adressen[$host] = ['ips' => $ips, 'bis' => $jetzt + self::GILT];
		}
		if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
			return [$host, []];
		}
		$ips = $this->adressen[$host]['ips'] ?? [];
		$ziel = ':' . (string)($teile['port'] ?? (($teile['scheme'] ?? '') === 'http' ? 80 : 443)) . ':'
			. ($ips === [] ? self::NIRGENDWO : implode(',', array_map(Serveradresse::fuerUrl(...), $ips)));
		// Alle Schreibweisen, unter denen curl nachschlagen kann: Umlaute umgewandelt, Punkt am Ende entfernt
		$ascii = idn_to_ascii(rtrim($host, '.'));
		$namen = [$host, rtrim($host, '.'), $ascii === false ? $host : $ascii];
		return [$host, array_map(static fn (string $n): string => $n . $ziel, array_values(array_unique($namen)))];
	}
}
