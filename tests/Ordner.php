<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests;

/** Wegwerf-Ordner für einen Test */
trait Ordner {
	private string $wegwerf = '';

	private function ordner(): string {
		if ($this->wegwerf === '') {
			$this->wegwerf = Hilfe\Arbeitsspeicher::ordner() . '/ks-test-' . bin2hex(random_bytes(6));
			mkdir($this->wegwerf, 0700);
		}
		return $this->wegwerf;
	}

	protected function tearDown(): void {
		if ($this->wegwerf !== '') {
			\OCA\Komplettsicherung\Rueckholung\Ganz\Ordnertausch::loeschen($this->wegwerf);
		}
	}
}
