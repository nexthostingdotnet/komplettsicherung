<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Liest Werte unbekannter Herkunft (JSON aus der Sicherung, Zeilen der Datenbank) mit geprüftem Typ. */
final class Feld {
	/** @param array<array-key, mixed> $a */
	public static function text(array $a, string $k): string {
		$w = $a[$k] ?? null;
		if (is_int($w) || is_float($w)) {
			return is_float($w) ? Dezimalzahl::kurz($w) : (string)$w;
		}
		if (!is_string($w)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
		}
		return $w;
	}

	/** @param array<array-key, mixed> $a */
	public static function textOderNull(array $a, string $k): ?string {
		return isset($a[$k]) ? self::text($a, $k) : null;
	}

	/** @param array<array-key, mixed> $a */
	public static function zahl(array $a, string $k): int {
		$w = $a[$k] ?? null;
		if (is_string($w) && preg_match('/^-?\d{1,18}$/', $w) === 1) {
			return (int)$w;
		}
		if (is_bool($w)) {
			return (int)$w;
		}
		if (!is_int($w)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
		}
		return $w;
	}

	/** @param array<array-key, mixed> $a */
	public static function zahlOderNull(array $a, string $k): ?int {
		return isset($a[$k]) ? self::zahl($a, $k) : null;
	}

	/** @param array<array-key, mixed> $a */
	public static function wahr(array $a, string $k): bool {
		return in_array($a[$k] ?? false, [true, 1, '1', 't', 'true'], true);
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return array<array-key, mixed>
	 */
	public static function feld(array $a, string $k): array {
		$w = $a[$k] ?? null;
		if (!is_array($w)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
		}
		return $w;
	}

	/**
	 * Liste von Feldern, höchstens $hoechstens Stück
	 *
	 * @param array<array-key, mixed> $a
	 * @return list<array<array-key, mixed>>
	 */
	public static function felder(array $a, string $k, int $hoechstens = 100000): array {
		$aus = [];
		/** @var mixed $w */
		foreach (self::feld($a, $k) as $w) {
			if (!is_array($w) || count($aus) >= $hoechstens) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
			}
			$aus[] = $w;
		}
		return $aus;
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return list<string>
	 */
	public static function texte(array $a, string $k): array {
		$aus = [];
		/** @var mixed $w */
		foreach (self::feld($a, $k) as $w) {
			if (!is_string($w)) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
			}
			$aus[] = $w;
		}
		return $aus;
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return list<string> Block-IDs
	 */
	public static function bloecke(array $a, string $k): array {
		$aus = self::texte($a, $k);
		foreach ($aus as $id) {
			if (preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, $k);
			}
		}
		return $aus;
	}

	/** @return array<array-key, mixed> */
	public static function json(string $text): array {
		try {
			/** @var mixed $w */
			$w = json_decode($text, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
		} catch (\JsonException) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'json');
		}
		if (!is_array($w)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'json');
		}
		return $w;
	}
}
