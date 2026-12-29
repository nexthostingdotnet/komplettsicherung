<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Eingaben für ein Speicherziel sind unvollständig oder unzulässig, mit einer Meldung je Feld für das Formular. */
final class EingabeFehler extends ZielFehler {
	/** @param array<string, string> $felder Feldname => Meldung */
	public function __construct(
		private array $felder,
	) {
		parent::__construct(self::EINSTELLUNG, implode(' ', $felder));
	}

	/**
	 * @return array<string, string>
	 * @psalm-api
	 */
	public function felder(): array {
		return $this->felder;
	}
}
