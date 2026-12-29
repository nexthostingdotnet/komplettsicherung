<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** HTTP-Status ohne genaueren Fehlercode auf unsere Codes abbilden. */
final class HttpFehler {
	/** @return ZielFehler::* */
	public static function code(int $status, string $text): string {
		return match (true) {
			$status === 507, $status === 403 && Servertext::klingtVoll($text) => ZielFehler::VOLL,
			$status === 401 => ZielFehler::ANMELDUNG,
			$status === 402 => ZielFehler::GESPERRT,
			$status === 403 => ZielFehler::RECHTE,
			$status === 404, $status === 410 => ZielFehler::FEHLT,
			$status === 408 => ZielFehler::VERBINDUNG,
			$status === 429 => ZielFehler::DROSSELUNG,
			// 423: kurz gesperrt durch einen anderen Zugriff (WebDAV)
			$status === 423, $status >= 500, $status < 400 => ZielFehler::SERVER,
			default => ZielFehler::EINSTELLUNG,
		};
	}
}
