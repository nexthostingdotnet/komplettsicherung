<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** Netz- und Zertifikatsfehler von curl in verständliche ZielFehler übersetzen (S3, WebDAV, FTP). */
final class CurlFehler {
	private const TLS = [
		CURLE_SSL_CONNECT_ERROR,
		CURLE_SSL_PEER_CERTIFICATE,
		CURLE_SSL_CACERT,
		CURLE_SSL_CACERT_BADFILE,
		CURLE_SSL_CERTPROBLEM,
		CURLE_SSL_CIPHER,
		CURLE_SSL_ENGINE_NOTFOUND,
		64, // CURLE_USE_SSL_FAILED: der Server bietet keine Verschlüsselung an
		83, // CURLE_SSL_ISSUER_ERROR
		90, // CURLE_SSL_PINNEDPUBKEYNOTMATCH
		91, // CURLE_SSL_INVALIDCERTSTATUS
	];

	/** @param string $text Fehlertext von curl; enthält Rechnernamen, aber keine Zugangsdaten */
	public static function zuZielFehler(int $nr, string $text, IL10N $l): ZielFehler {
		$grund = Servertext::saeubern($text);
		if (in_array($nr, self::TLS, true)) {
			$meldung = str_contains($grund, 'expired')
				? $l->t('The certificate of the server has expired.')
				: $l->t('No secure connection to the server is possible.');
			return new ZielFehler(ZielFehler::VERBINDUNG, trim($meldung . ' ' . $grund));
		}
		$meldung = match ($nr) {
			CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY => $l->t('The server name could not be resolved.'),
			CURLE_COULDNT_CONNECT => $l->t('The server does not accept the connection.'),
			CURLE_OPERATION_TIMEDOUT => $l->t('The server did not answer in time.'),
			CURLE_FILESIZE_EXCEEDED, CURLE_ABORTED_BY_CALLBACK => $l->t('The file is larger than allowed.'),
			default => $l->t('The connection to the server was interrupted.'),
		};
		$code = $nr === CURLE_FILESIZE_EXCEEDED || $nr === CURLE_ABORTED_BY_CALLBACK ? ZielFehler::SERVER : ZielFehler::VERBINDUNG;
		return new ZielFehler($code, trim($meldung . ' ' . $grund));
	}

	/**
	 * Optionen, die eine zu große Antwort abbrechen. CURLOPT_MAXFILESIZE allein greift nur, wenn der Server die Länge vorher nennt; sonst
	 * füllte er den Speicher.
	 *
	 * @return array<int, mixed>
	 */
	public static function grenze(int $hoechstens): array {
		return [
			CURLOPT_MAXFILESIZE => $hoechstens,
			CURLOPT_NOPROGRESS => false,
			CURLOPT_PROGRESSFUNCTION => static fn (mixed $_curl, int|float $_ganz, int|float $da): int => $da > $hoechstens ? 1 : 0,
		];
	}

	/**
	 * Zeitgrenze für eine Übertragung: reicht bis hinunter zu 16 KiB/s. Ganz stehende Leitungen beendet vorher die
	 * Mindestgeschwindigkeit (LEERLAUF).
	 */
	public static function zeitgrenze(int $bytes): int {
		return 120 + intdiv(max(0, $bytes), 16384);
	}

	/** Sekunden ohne nennenswerten Datenfluss (unter 1 KiB/s), nach denen eine Übertragung als hängend gilt */
	public const LEERLAUF = 90;
	public const VERBINDEN = 15;
	/** Größte Datei, die ein Stück in den Speicher gelesen wird */
	public const MAX_LESEN = 67108864;
	/** Größte Menge an Antwortzeilen (FTP) */
	public const MAX_ANTWORT = 1048576;
	/** Weder eine Auflistung noch ein Ordnerbaum von uns wird je so groß */
	public const MAX_ORDNER = 100000;
}
