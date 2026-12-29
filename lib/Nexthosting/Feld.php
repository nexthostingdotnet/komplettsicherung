<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

/** Werte aus fremdem JSON holen: stimmen Typ oder Form nicht, gibt es null. */
final class Feld {
	/**
	 * @param array<array-key, mixed> $daten
	 * @param non-empty-string $muster
	 */
	public static function text(array $daten, string $name, string $muster = '/\A[^\p{C}]{1,255}\z/u'): ?string {
		/** @var mixed $wert */
		$wert = $daten[$name] ?? null;
		return is_string($wert) && preg_match($muster, $wert) === 1 ? $wert : null;
	}

	/** @param array<array-key, mixed> $daten */
	public static function zahl(array $daten, string $name): ?int {
		/** @var mixed $wert */
		$wert = $daten[$name] ?? null;
		return is_int($wert) && $wert >= 0 ? $wert : null;
	}

	/** @param array<array-key, mixed> $daten */
	public static function ja(array $daten, string $name): ?bool {
		/** @var mixed $wert */
		$wert = $daten[$name] ?? null;
		return is_bool($wert) ? $wert : null;
	}

	/**
	 * @param array<array-key, mixed> $daten
	 * @return array<array-key, mixed>|null
	 */
	public static function liste(array $daten, string $name): ?array {
		/** @var mixed $wert */
		$wert = $daten[$name] ?? null;
		return is_array($wert) ? $wert : null;
	}
}
