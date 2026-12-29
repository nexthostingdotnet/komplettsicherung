<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** AWS Signature Version 4 mit Kopfzeilen (https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html). */
final class S3Signatur {
	public function __construct(
		private string $schluesselId,
		#[\SensitiveParameter]
		private string $geheim,
		private string $region,
		private string $dienst = 's3',
	) {
	}

	/**
	 * Unterschreibt alle übergebenen Kopfzeilen und ergänzt „x-amz-date“ und „Authorization“.
	 *
	 * @param string $pfad fertig kodiert, siehe pfad()
	 * @param array<string, string> $abfrage unkodiert
	 * @param array<string, string> $kopf muss „host“ enthalten
	 * @param string $pruefsumme SHA-256 des Inhalts, hex
	 * @return array<string, string>
	 */
	public function kopf(string $methode, string $pfad, array $abfrage, array $kopf, string $pruefsumme, int $zeit): array {
		$datum = gmdate('Ymd\THis\Z', $zeit);
		$kopf['x-amz-date'] = $datum;
		$klein = [];
		foreach ($kopf as $name => $wert) {
			$klein[strtolower($name)] = trim((string)preg_replace('/ +/', ' ', $wert));
		}
		ksort($klein, SORT_STRING);
		$zeilen = '';
		foreach ($klein as $name => $wert) {
			$zeilen .= $name . ':' . $wert . "\n";
		}
		$namen = implode(';', array_keys($klein));
		$anfrage = implode("\n", [$methode, $pfad, self::abfrage($abfrage), $zeilen, $namen, $pruefsumme]);
		$bereich = implode('/', [substr($datum, 0, 8), $this->region, $this->dienst, 'aws4_request']);
		$text = implode("\n", ['AWS4-HMAC-SHA256', $datum, $bereich, hash('sha256', $anfrage)]);

		$schluessel = 'AWS4' . $this->geheim;
		foreach (explode('/', $bereich) as $teil) {
			$schluessel = hash_hmac('sha256', $teil, $schluessel, true);
		}
		$kopf['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->schluesselId . '/' . $bereich
			. ', SignedHeaders=' . $namen . ', Signature=' . hash_hmac('sha256', $text, $schluessel);
		return $kopf;
	}

	/** Pfad für URL und Unterschrift: jeder Teil einfach kodiert, „/“ bleibt. */
	public static function pfad(string $pfad): string {
		return implode('/', array_map('rawurlencode', explode('/', $pfad)));
	}

	/** @param array<string, string> $abfrage */
	public static function abfrage(array $abfrage): string {
		$teile = [];
		foreach ($abfrage as $name => $wert) {
			$teile[rawurlencode($name)] = rawurlencode($wert);
		}
		ksort($teile, SORT_STRING);
		$aus = [];
		foreach ($teile as $name => $wert) {
			$aus[] = $name . '=' . $wert;
		}
		return implode('&', $aus);
	}
}
