<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

/** Sichert den Zwischenstand eines Laufs. */
interface Punkt {
	/**
	 * Zustand und Zwischenstand festschreiben. Danach darf der Prozess an jeder Stelle sterben.
	 *
	 * @param array<array-key, mixed> $daten
	 * @throws LaufFehler ABGEBROCHEN oder VERMIETUNG_VERLOREN
	 */
	public function setzen(string $zustand, array $daten): void;
}
