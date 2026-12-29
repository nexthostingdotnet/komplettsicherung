<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

/**
 * Zeitbudget eines Laufs: Jobs hören nach einem Paket sauber auf, wenn das Budget verbraucht ist, und setzen beim
 * nächsten Lauf fort. null = ohne Grenze (occ).
 */
final class Zeitbudget {
	private Stoppuhr $seit;

	public function __construct(
		private ?int $sekunden,
	) {
		$this->seit = new Stoppuhr();
	}

	public static function fuerJob(bool $cron): self {
		return new self($cron ? 240 : 20);
	}

	public function abgelaufen(): bool {
		return $this->sekunden !== null && $this->seit->vergangen() >= $this->sekunden;
	}

	/** Verbleibende Sekunden (INF ohne Grenze) */
	public function rest(): float {
		return $this->sekunden === null ? INF : max(0.0, $this->sekunden - $this->seit->vergangen());
	}
}
