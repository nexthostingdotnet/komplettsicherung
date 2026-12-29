<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class TexteTest extends TestCase {
	/** Nextcloud schickt jeden Text durch vsprintf: Ein einzelnes % darin lässt sonst den ganzen Befehl verschwinden. */
	public function testKeinEinzelnesProzentzeichen(): void {
		$zahl = 0;
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../lib', \FilesystemIterator::SKIP_DOTS)) as $f) {
			preg_match_all("/->t\\('((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents((string)$f), $m);
			foreach ($m[1] as $text) {
				$zahl++;
				self::assertSame(0, preg_match('/%(?!\d+\$s|%)/', str_replace('%%', '', $text)), $text);
			}
		}
		self::assertGreaterThan(40, $zahl);
	}
}
