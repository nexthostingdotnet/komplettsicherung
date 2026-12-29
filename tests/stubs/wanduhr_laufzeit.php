<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Die Uhren des Rechners, in Tests verstellbar: Ein Aufruf ohne führenden Schrägstrich findet zuerst die Funktion im eigenen Namensraum.
// Dass die Uhr mitten in einem Lauf zurückspringt (Abgleich mit dem Zeitserver, fortgesetzte virtuelle Maschine), lässt sich nur so nachstellen.

namespace OCA\Komplettsicherung\Tests\Hilfe {
	final class Wanduhr {
		/** So weit geht die Uhr falsch, in Sekunden */
		public static float $versatz = 0.0;
		/** So viele Sekunden mehr sind vergangen, seit der Rechner läuft */
		public static int $vergangen = 0;
		/** @var array{int, float}|null nach so vielen Blicken auf eine der Uhren springt die Uhrzeit um so viele Sekunden */
		public static ?array $sprung = null;

		public static function richtig(): void {
			self::$versatz = 0.0;
			self::$vergangen = 0;
			self::$sprung = null;
		}

		public static function uhrzeit(): float {
			self::blick();
			return \microtime(true) + self::$versatz;
		}

		public static function laufzeit(): int {
			self::blick();
			return \hrtime(true) + self::$vergangen * 1_000_000_000;
		}

		private static function blick(): void {
			if (self::$sprung !== null && self::$sprung[0]-- <= 0) {
				self::$versatz += self::$sprung[1];
				self::$sprung = null;
			}
		}
	}
}

namespace OCA\Komplettsicherung\Lauf {
	use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;

	function microtime(bool $_zahl = false): float {
		return Wanduhr::uhrzeit();
	}

	function hrtime(bool $_zahl = false): int {
		return Wanduhr::laufzeit();
	}
}

namespace OCA\Komplettsicherung\Quelle {
	use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;

	function time(): int {
		return (int)Wanduhr::uhrzeit();
	}
}

namespace OCA\Komplettsicherung\Ablage {
	use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;

	function microtime(bool $_zahl = false): float {
		return Wanduhr::uhrzeit();
	}

	function hrtime(bool $_zahl = false): int {
		return Wanduhr::laufzeit();
	}
}

namespace OCA\Komplettsicherung\Rueckholung\Dateien {
	use OCA\Komplettsicherung\Tests\Hilfe\Wanduhr;

	function microtime(bool $_zahl = false): float {
		return Wanduhr::uhrzeit();
	}

	function hrtime(bool $_zahl = false): int {
		return Wanduhr::laufzeit();
	}
}
