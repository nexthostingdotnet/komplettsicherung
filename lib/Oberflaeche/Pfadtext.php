<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

/**
 * Pfade aus der Sicherung sind Bytes, JSON kennt nur UTF-8. Was kein UTF-8 ist, reist als „base64:…“; angezeigt wird daneben ein
 * lesbarer Name.
 */
final class Pfadtext {
	private const VORSATZ = 'base64:';

	public static function hin(string $roh): string {
		return !str_starts_with($roh, self::VORSATZ) && mb_check_encoding($roh, 'UTF-8') ? $roh : self::VORSATZ . base64_encode($roh);
	}

	/** @throws \InvalidArgumentException kein gültiges Base64 */
	public static function her(string $text): string {
		if (!str_starts_with($text, self::VORSATZ)) {
			return $text;
		}
		$roh = base64_decode(substr($text, strlen(self::VORSATZ)), true);
		return $roh !== false ? $roh : throw new \InvalidArgumentException('pfad');
	}

	public static function anzeige(string $roh): string {
		return mb_scrub($roh, 'UTF-8');
	}
}
