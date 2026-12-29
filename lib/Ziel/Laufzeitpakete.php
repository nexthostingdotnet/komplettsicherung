<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use Composer\Autoload\ClassLoader;

/**
 * Lädt das mitgelieferte phpseclib 3 erst, wenn SFTP gebraucht wird.
 *
 * Composer stellt sich beim Laden VOR alle anderen Autoloader. Bringt Nextcloud dasselbe Paket mit (phpseclib 3
 * ab Nextcloud 35), kämen dann Klassen aus zwei Fassungen durcheinander. Darum hängen wir uns hinten an:
 * Was der Server hat, gewinnt; unsere Fassung füllt nur die Lücke. phpseclib 2 (Nextcloud 34) stört nicht, es hat einen
 * anderen Namensraum (phpseclib statt phpseclib3).
 */
final class Laufzeitpakete {
	private static bool $geladen = false;

	public static function laden(): void {
		if (self::$geladen) {
			return;
		}
		$datei = __DIR__ . '/../../vendor/autoload.php';
		if (is_file($datei)) {
			/**
			 * @var mixed $lader
			 * @psalm-suppress UnresolvableInclude
			 */
			$lader = require_once $datei;
			if ($lader instanceof ClassLoader) {
				$lader->unregister();
				$lader->register();
			}
		}
		self::$geladen = true;
	}
}
