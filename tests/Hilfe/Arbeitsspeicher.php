<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

/**
 * Wo Tests ihre Wegwerf-Ordner anlegen: im Arbeitsspeicher, wenn es dort genug Platz gibt. Die App ruft nach jedem Pack und jeder Kennung
 * fsync() auf; auf einer Festplatte wartet eine Testreihe mit tausenden Abbrüchen fast nur darauf.
 */
final class Arbeitsspeicher {
	private const ORDNER = '/dev/shm';
	private const MINDESTENS = 2147483648;

	public static function ordner(): string {
		$frei = is_writable(self::ORDNER) ? disk_free_space(self::ORDNER) : false;
		return $frei !== false && $frei >= self::MINDESTENS ? self::ORDNER : sys_get_temp_dir();
	}
}
