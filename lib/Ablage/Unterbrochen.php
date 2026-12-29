<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Zeitbudget mitten in einem tiefen Durchgang verbraucht; der Aufrufer macht beim nächsten Mal weiter. */
final class Unterbrochen extends \RuntimeException {
}
