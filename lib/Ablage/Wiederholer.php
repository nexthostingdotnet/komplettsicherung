<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Wiederholt bei vorübergehenden Fehlern des Speichers mit wachsender Pause (1, 2, 4, 8, 16 s, je bis zu 25 % länger). */
class Wiederholer {
	private const VERSUCHE = 6;

	/** @var \Closure(float): void */
	private \Closure $pause;
	/** @var (\Closure(): float)|null */
	private ?\Closure $rest = null;

	/** @param (\Closure(float): void)|null $pause nur für Tests */
	public function __construct(?\Closure $pause = null) {
		$this->pause = $pause ?? static function (float $sekunden): void {
			usleep(max(0, (int)($sekunden * 1000000)));
		};
	}

	/**
	 * Wie viele Sekunden der laufende Aufruf noch hat. Reicht das nicht für die nächste Pause, endet er mit dem Fehler, und
	 * der Lauf versucht es beim nächsten Mal wieder.
	 *
	 * @param (\Closure(): float)|null $rest
	 */
	public function begrenzen(?\Closure $rest): void {
		$this->rest = $rest;
	}

	/**
	 * @template T
	 * @param \Closure(): T $tun
	 * @return T
	 * @throws ZielFehler
	 */
	public function mit(\Closure $tun): mixed {
		for ($versuch = 1; ; $versuch++) {
			try {
				return $tun();
			} catch (ZielFehler $e) {
				$this->warten($e, $versuch);
			}
		}
	}

	/** Pause vor dem nächsten Versuch, oder der Fehler, wenn sich keiner mehr lohnt. */
	public function warten(ZielFehler $e, int $versuch): void {
		$pause = (2 ** ($versuch - 1)) * (1.0 + random_int(0, 250) / 1000);
		if (!$e->voruebergehend() || $versuch >= self::VERSUCHE || ($this->rest !== null && ($this->rest)() < $pause)) {
			throw $e;
		}
		($this->pause)($pause);
	}
}
