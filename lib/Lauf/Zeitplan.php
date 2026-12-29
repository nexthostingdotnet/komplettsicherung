<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

/** Täglich zur gewählten Uhrzeit. Versäumtes (Server aus) wird beim nächsten Mal nachgeholt, aber nur einmal. */
final class Zeitplan {
	/**
	 * Letzter geplanter Zeitpunkt vor oder genau jetzt.
	 */
	public static function letzterTermin(int $jetzt, string $uhrzeit, \DateTimeZone $zone): int {
		[$h, $m] = [(int)substr($uhrzeit, 0, 2), (int)substr($uhrzeit, 3, 2)];
		$heute = (new \DateTimeImmutable('@' . $jetzt))->setTimezone($zone)->setTime($h, $m);
		if ($heute->getTimestamp() > $jetzt) {
			$heute = $heute->modify('-1 day')->setTime($h, $m);
		}
		return $heute->getTimestamp();
	}

	/** Nächster Termin nach jetzt */
	public static function naechsterTermin(int $jetzt, string $uhrzeit, \DateTimeZone $zone): int {
		[$h, $m] = [(int)substr($uhrzeit, 0, 2), (int)substr($uhrzeit, 3, 2)];
		$heute = (new \DateTimeImmutable('@' . $jetzt))->setTimezone($zone)->setTime($h, $m);
		if ($heute->getTimestamp() <= $jetzt) {
			$heute = $heute->modify('+1 day')->setTime($h, $m);
		}
		return $heute->getTimestamp();
	}

	/**
	 * @param int $letzterStart Beginn des letzten geplanten Laufs, 0 = nie
	 * @param int $seit seit wann der Zeitplan an ist: Einschalten löst nicht sofort den Termin von heute früh aus
	 */
	public static function faellig(int $jetzt, int $letzterStart, int $seit, string $uhrzeit, \DateTimeZone $zone): bool {
		$termin = self::letzterTermin($jetzt, $uhrzeit, $zone);
		// Liegt der letzte Start in der Zukunft, stand die Uhr falsch; dann zählt er nicht
		$davor = self::letzterTermin($letzterStart > $jetzt ? 0 : $letzterStart, $uhrzeit, $zone);
		// Nach Tagen vergleichen: In der Nacht der Zeitumstellung gibt es manche Uhrzeit zweimal
		$tag = static fn (int $t): string => (new \DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d');
		return $tag($termin) > $tag($davor) && $termin >= $seit;
	}
}
