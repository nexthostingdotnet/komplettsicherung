<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Liefert die eingerichtete Ablage. Umgesetzt von AblageDienst; öffnet erst beim ersten Zugriff. */
interface AblageZugang {
	/**
	 * @throws \OCA\Komplettsicherung\Lauf\LaufFehler NICHT_EINGERICHTET
	 * @throws \OCA\Komplettsicherung\Ziel\ZielFehler
	 */
	public function ablage(): Ablage;
}
