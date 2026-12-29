<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

/**
 * Wie viel Zeit ist vergangen? Die Uhrzeit allein sagt das nicht: Wird die Uhr zurückgestellt, scheint die Zeit zu stehen. Zeitscheiben
 * hörten dann nicht auf, Sperren würden nicht verlängert, und niemand sähe nach, ob die Ablage noch diesem Server gehört. Die zweite Uhr
 * (hrtime) läuft gleichmäßig, steht aber, während der Rechner schläft. Es gilt, was mehr anzeigt: Zu früh nachsehen schadet nicht.
 */
final class Stoppuhr {
	private float $uhrzeit = 0.0;
	private int $laufzeit = 0;

	public function __construct() {
		$this->neu();
	}

	/** Ab jetzt von vorn zählen */
	public function neu(): void {
		$this->uhrzeit = microtime(true);
		$this->laufzeit = hrtime(true);
	}

	/** Sekunden seit neu(), nie weniger als wirklich vergangen sind */
	public function vergangen(): float {
		return max((hrtime(true) - $this->laufzeit) / 1_000_000_000, microtime(true) - $this->uhrzeit);
	}
}
