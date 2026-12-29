<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Rechnet mit Dezimalzahlen als Text: Ein float hätte schon beim Lesen Stellen verloren. */
final class Dezimalzahl {
	/** Steht vor den acht Bytes einer Gleitkommazahl auf dem Weg nach SQLite, siehe Verbindung::gleitgenau() */
	public const KENNZEICHEN = "\0ks";

	/** Mehr Stellen kennt keine Datenbank; ein erfundener Exponent füllte sonst den Speicher */
	private const STELLEN = 140000;

	/**
	 * Eine Schreibweise je Zahl: ohne Exponent, ohne überflüssige Nullen, ohne „-0“. 1.50 und 1.5e0 werden zu 1.5.
	 *
	 * @return string|null null = keine Zahl
	 */
	public static function rein(string $w): ?string {
		if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d{1,7}))?$/D', $w, $m) !== 1 || $m[2] . ($m[3] ?? '') === '') {
			return null;
		}
		$ganz = $m[2];
		$bruch = $m[3] ?? '';
		$e = (int)($m[4] ?? 0);
		if (abs($e) > self::STELLEN) {
			return null;
		}
		if ($e > 0) {
			$bruch = str_pad($bruch, $e, '0');
			$ganz .= substr($bruch, 0, $e);
			$bruch = substr($bruch, $e);
		} elseif ($e < 0) {
			$ganz = str_pad($ganz, -$e, '0', STR_PAD_LEFT);
			$bruch = substr($ganz, $e) . $bruch;
			$ganz = substr($ganz, 0, $e);
		}
		$ganz = ltrim($ganz, '0');
		$bruch = rtrim($bruch, '0');
		if ($ganz . $bruch === '') {
			return '0';
		}
		return ($m[1] === '-' ? '-' : '') . ($ganz === '' ? '0' : $ganz) . ($bruch === '' ? '' : '.' . $bruch);
	}

	/**
	 * Kürzeste Schreibweise, die genau dieses float ergibt. json_encode() und (string) richten sich nach „serialize_precision“ und
	 * „precision“ in der php.ini: Dieselbe Zahl sähe je nach Server anders aus oder verlöre Stellen. Hier zählt keine Einstellung.
	 */
	public static function kurz(float $f): string {
		/** @psalm-suppress InvalidArgument −1 heißt seit PHP 8: so viele Stellen wie nötig */
		return is_finite($f) ? strtolower(sprintf('%.*H', -1, $f)) : (is_nan($f) ? 'NaN' : ($f > 0 ? 'Infinity' : '-Infinity'));
	}

	/** Dasselbe ohne Exponent; nur endliche Werte */
	public static function ausGleit(float $f): string {
		return self::rein(self::kurz($f)) ?? '0';
	}

	/**
	 * Auf so viele Stellen, wie die Spalte hat: hinten kaufmännisch gerundet, vorn höchstens lauter Neunen
	 *
	 * @param string $rein aus rein()
	 */
	public static function passend(string $rein, int $gesamt, int $nachkomma): string {
		$minus = str_starts_with($rein, '-');
		$teile = explode('.', ltrim($rein, '-'));
		$ganz = $teile[0];
		$bruch = $teile[1] ?? '';
		if (strlen($bruch) > $nachkomma) {
			$auf = substr($bruch, $nachkomma, 1) >= '5';
			$ziffern = $ganz . substr($bruch, 0, $nachkomma);
			for ($i = strlen($ziffern) - 1; $auf && $i >= 0; $i--) {
				$auf = $ziffern[$i] === '9';
				$ziffern[$i] = $auf ? '0' : (string)((int)$ziffern[$i] + 1);
			}
			$ziffern = ($auf ? '1' : '') . $ziffern;
			$ganz = substr($ziffern, 0, strlen($ziffern) - $nachkomma);
			$bruch = $nachkomma > 0 ? substr($ziffern, -$nachkomma) : '';
		}
		$vorn = max(0, $gesamt - $nachkomma);
		if (strlen(ltrim($ganz, '0')) > $vorn) {
			$ganz = str_repeat('9', $vorn);
			$bruch = str_repeat('9', $nachkomma);
		}
		return self::rein(($minus ? '-' : '') . $ganz . '.' . $bruch) ?? '0';
	}

	/** Ganze Zahlen aus rein() vergleichen; sie können größer sein als ein int */
	public static function kleiner(string $a, string $b): bool {
		$ma = str_starts_with($a, '-');
		$mb = str_starts_with($b, '-');
		if ($ma !== $mb) {
			return $ma;
		}
		$v = strlen($a) <=> strlen($b) ?: strcmp($a, $b);
		return $ma ? $v > 0 : $v < 0;
	}
}
