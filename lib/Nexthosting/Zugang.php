<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

/**
 * S3-Zugang aus einer Antwort von abholen oder erneuern.
 *
 * @psalm-type ZugangDaten = array{endpunkt: string, region: string, pfad_stil: bool, bereich: string, schluessel_id: string}
 */
final class Zugang {
	public function __construct(
		public readonly string $endpunkt,
		public readonly string $region,
		public readonly bool $pfadStil,
		public readonly string $bereich,
		public readonly string $schluesselId,
		#[\SensitiveParameter]
		private string $geheim,
	) {
	}

	public function geheim(): string {
		return $this->geheim;
	}

	/** @return ZugangDaten ohne den geheimen Schlüssel */
	public function daten(): array {
		return ['endpunkt' => $this->endpunkt, 'region' => $this->region, 'pfad_stil' => $this->pfadStil, 'bereich' => $this->bereich, 'schluessel_id' => $this->schluesselId];
	}

	/** Für var_dump und Stapelspuren mit Objekten */
	public function __debugInfo(): array {
		return $this->daten();
	}
}
