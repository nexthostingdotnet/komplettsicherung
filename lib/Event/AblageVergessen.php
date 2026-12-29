<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Event;

use OCP\EventDispatcher\Event;

/**
 * Schlüssel und Verzeichnis der Ablage wurden auf diesem Server entfernt (occ komplettsicherung:entfernen oder Oberfläche). Am Ziel ist
 * nichts gelöscht. Wer Zugangsdaten zum Speicher hält, vergisst sie jetzt.
 *
 * @psalm-api
 */
class AblageVergessen extends Event {
}
