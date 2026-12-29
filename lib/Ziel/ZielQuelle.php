<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Liefert das eingerichtete Speicherziel. Umgesetzt von ZielFabrik. */
interface ZielQuelle {
	/** @throws ZielFehler EINSTELLUNG, wenn kein Speicher eingerichtet ist */
	public function oeffnen(): Speicherziel;
}
