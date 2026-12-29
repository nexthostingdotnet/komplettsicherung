<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Namen am Ziel: mit „/“ getrennt, je Teil nur [a-zA-Z0-9._-], nie „.“ oder „..“. */
final class Zielname {
	/** Endung angefangener Dateien, siehe Speicherziel::schreiben() */
	private const REST = '.teil';

	/** @throws ZielFehler */
	public static function pruefen(string $name): void {
		foreach (explode('/', $name) as $teil) {
			if (!self::teilGueltig($teil)) {
				throw new ZielFehler(ZielFehler::EINSTELLUNG, 'Invalid file name');
			}
		}
		if (self::istRest($name)) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, 'Invalid file name');
		}
	}

	/** Ordner für auflisten(): leer = alles, ein „/“ am Ende ist erlaubt. */
	public static function ordner(string $ordner): string {
		$ordner = rtrim($ordner, '/');
		if ($ordner !== '') {
			self::pruefen($ordner);
		}
		return $ordner;
	}

	public static function teilGueltig(string $teil): bool {
		return strlen($teil) <= 255 && $teil !== '.' && $teil !== '..' && preg_match('/\A[a-zA-Z0-9._-]+\z/', $teil) === 1;
	}

	public static function gueltig(string $name): bool {
		foreach (explode('/', $name) as $teil) {
			if (!self::teilGueltig($teil)) {
				return false;
			}
		}
		return true;
	}

	public static function istRest(string $name): bool {
		return str_ends_with($name, self::REST);
	}

	/** Eigener Zwischenname je Versuch, damit sich zwei Schreiber derselben Datei nicht mischen. */
	public static function zwischenname(string $name): string {
		return $name . '.' . bin2hex(random_bytes(4)) . self::REST;
	}
}
