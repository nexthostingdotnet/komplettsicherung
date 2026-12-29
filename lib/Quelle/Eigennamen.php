<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

/**
 * Namen, unter denen diese App, der Updater und SQLite etwas neben die Ordner der Nutzer legen. Benutzernamen sind frei wählbar:
 * „anna.log“, „updater-anna“ oder „komplettsicherung-test“ sind Heimatordner. Deshalb zählt nur der genaue Name samt Kennung und,
 * ob es ein Ordner oder eine Datei ist. Sichern und Zurückholen entscheiden beide hiermit.
 */
final class Eigennamen {
	/** Protokoll der Rückholung der ganzen Nextcloud */
	public const PROTOKOLL = 'komplettsicherung-rueckholung';
	/** Zeit und Kennung einer Rückholung, siehe kennung() */
	private const KENNUNG = '\d{8}-\d{6}-[0-9a-f]{8}';

	/** Neue Kennung für die Kopien einer Rückholung */
	public static function kennung(string $lauf): string {
		return gmdate('Ymd-His') . '-' . $lauf;
	}

	/** Arbeitskopie oder Protokoll der Rückholung im Datenverzeichnis */
	public static function kopie(string $name, bool $ordner): bool {
		return $ordner && ($name === self::PROTOKOLL || preg_match('/\Akomplettsicherung-(vorher|neu)-' . self::KENNUNG . '\z/', $name) === 1);
	}

	/** Arbeitskopie der Rückholung neben Apps und Themes */
	public static function versteckteKopie(string $name, bool $ordner): bool {
		return $ordner && preg_match('/\A\.komplettsicherung-(vorher|neu)-' . self::KENNUNG . '\z/', $name) === 1;
	}

	public static function updater(string $name, bool $ordner, string $instanz): bool {
		return $ordner && $instanz !== '' && $name === 'updater-' . $instanz;
	}

	/**
	 * Fundbüro von ext4 oben auf einer eigenen Festplatte: gehört root, ist für den Webserver nicht lesbar und enthält nichts von
	 * Nextcloud. Ein „+“ ist in Benutzernamen nicht erlaubt.
	 */
	public static function fundbuero(string $name, bool $ordner): bool {
		return $ordner && $name === 'lost+found';
	}

	public static function log(string $name, bool $ordner): bool {
		return !$ordner && preg_match('/\.log(\.\d+)?(\.gz)?\z/', $name) === 1;
	}

	/** Die SQLite-Datei, ihre Begleiter, das Abbild fürs Sichern und die Kopien daneben aus einer Rückholung */
	public static function sqlite(string $name, bool $ordner, string $datei): bool {
		return !$ordner && $datei !== '' && preg_match('/\A(' . preg_quote($datei, '/') . '(\.ks(neu|vorher)-[0-9a-f]{8})?|komplettsicherung-abbild-[0-9a-f]{12}\.db)(-wal|-shm|-journal)?\z/', $name) === 1;
	}
}
