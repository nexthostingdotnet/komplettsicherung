<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/** Teil einer Datei über HTTP lesen (Range). Manche Server beachten Range nicht und schicken alles. */
final class Teilstueck {
	/**
	 * @param \Closure(string): HttpAntwort $holen bekommt die Kopfzeile „Range“, liefert 200, 206 oder 416
	 * @throws ZielFehler
	 */
	public static function lesen(int $ab, int $laenge, \Closure $holen, IL10N $l): string {
		if ($laenge <= 0) {
			return '';
		}
		$antwort = $holen('bytes=' . (string)$ab . '-' . (string)($ab + $laenge - 1));
		$inhalt = match ($antwort->status) {
			206 => self::ausschnitt($antwort, $ab, $laenge),
			// „rclone serve s3“ nennt den Ausschnitt, antwortet aber mit 200
			200 => $antwort->kopf('Content-Range') !== '' ? self::ausschnitt($antwort, $ab, $laenge) : substr($antwort->inhalt, $ab, $laenge),
			default => '',
		};
		return self::pruefen($inhalt, $laenge, $l);
	}

	/** Nextcloud schickt auf „bytes=0-0“ die ganze Datei, mit Status 206: Es gilt der Anfang laut „Content-Range“. */
	private static function ausschnitt(HttpAntwort $antwort, int $ab, int $laenge): string {
		if (preg_match('~^bytes (\d+)-~', $antwort->kopf('Content-Range'), $t) !== 1) {
			return $antwort->inhalt;
		}
		return (int)$t[1] === $ab ? substr($antwort->inhalt, 0, $laenge) : '';
	}

	/** @throws ZielFehler */
	public static function pruefen(string $inhalt, int $laenge, IL10N $l): string {
		if (strlen($inhalt) !== $laenge) {
			throw new ZielFehler(ZielFehler::FEHLT, $l->t('The file at the storage is shorter than expected.'));
		}
		return $inhalt;
	}

	/**
	 * Größe aus der Antwort auf HEAD. Apache lässt „Content-Length“ dort bei leeren Dateien weg; dann verrät sie ein
	 * Teilabruf des ersten Bytes.
	 *
	 * @param \Closure(string): HttpAntwort $holen wie bei lesen()
	 * @throws ZielFehler
	 */
	public static function groesse(HttpAntwort $kopf, \Closure $holen, IL10N $l): int {
		$laenge = $kopf->kopf('Content-Length');
		if (ctype_digit($laenge)) {
			return (int)$laenge;
		}
		$antwort = $holen('bytes=0-0');
		if ($antwort->status === 200) {
			return strlen($antwort->inhalt);
		}
		if (preg_match('~/(\d+)$~', $antwort->kopf('Content-Range'), $t) === 1) {
			return (int)$t[1];
		}
		throw new ZielFehler(ZielFehler::SERVER, $l->t('The server does not state the size of the file.'));
	}
}
