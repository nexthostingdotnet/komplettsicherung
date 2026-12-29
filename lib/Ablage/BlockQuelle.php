<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Liest Blöcke zurück, entschlüsselt und nachgerechnet. */
interface BlockQuelle {
	/**
	 * @param 'd'|'b'|'t'|'s'|'k' $art
	 * @throws AblageFehler Block fehlt, ist beschädigt oder gehört zu einem anderen Schlüssel
	 * @throws \OCA\Komplettsicherung\Ziel\ZielFehler Speicher nicht erreichbar
	 */
	public function holen(string $art, string $id): string;
}
