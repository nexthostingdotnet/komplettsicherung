<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use PHPUnit\Framework\TestCase;

final class NeuesterTest extends TestCase {
	public function testNeuesterStand(): void {
		self::assertSame(['neuester' => null, 'neuere_unlesbar' => 0], GanzRueckholung::neuester([], 1000));
		$liste = [
			['id' => 'zukunft', 'zeit' => 99999, 'lesbar' => true, 'zukunft' => true],
			['id' => 'kaputt', 'zeit' => 900, 'lesbar' => false, 'zukunft' => false],
			['id' => 'gut', 'zeit' => 800, 'lesbar' => true, 'zukunft' => false],
			['id' => 'alt kaputt', 'zeit' => 700, 'lesbar' => false, 'zukunft' => false],
			['id' => 'alt', 'zeit' => 600],
		];
		self::assertSame(['neuester' => ['id' => 'gut', 'zeit' => 800, 'alter' => 200], 'neuere_unlesbar' => 1], GanzRueckholung::neuester($liste, 1000));
		self::assertSame('alt', GanzRueckholung::neuester([$liste[4]], 500)['neuester']['id'] ?? null);
		self::assertSame(0, GanzRueckholung::neuester([$liste[4]], 500)['neuester']['alter'] ?? null);
	}
}
