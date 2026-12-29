<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\Staende;

/** Stände und Verzeichnisse aus der eingerichteten Ablage. */
final class AblageStaende implements StandQuelle {
	public function __construct(
		private Staende $staende,
		private BaumLeser $leser,
	) {
	}

	#[\Override]
	public function liste(): array {
		return $this->staende->liste();
	}

	#[\Override]
	public function lesen(string $id): array {
		return $this->staende->lesen($id);
	}

	#[\Override]
	public function eintraege(string $baumId): \Generator {
		yield from $this->leser->eintraege($baumId);
	}
}
