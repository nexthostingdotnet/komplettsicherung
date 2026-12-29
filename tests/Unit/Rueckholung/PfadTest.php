<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Rueckholung\Dateien\BlockStrom;
use OCA\Komplettsicherung\Rueckholung\Dateien\Pfad;
use OCA\Komplettsicherung\Rueckholung\Dateien\Stoebern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PfadTest extends TestCase {
	/** @return list<array{string}> */
	public static function boese(): array {
		return [['..'], ['daten/../config'], ['daten/alice/files/..'], ['/etc/passwd'], ['daten//alice'], ['daten/'], ["daten/a\0b"], ['daten/./a'], ['daten\\..\\x'],
			["daten/a\nb"], [str_repeat('a/', 600) . 'a'], ['daten/' . str_repeat('x', 1001)], ['apps'], ['']];
	}

	#[DataProvider('boese')]
	public function testBoesePfade(string $pfad): void {
		$this->expectException(\InvalidArgumentException::class);
		Stoebern::zerlegen($pfad);
	}

	public function testGutePfade(): void {
		self::assertSame(['daten', ['alice', 'files', 'Fotos & mehr..', '...']], Stoebern::zerlegen('daten/alice/files/Fotos & mehr../...'));
		self::assertSame(['apps/0', ['spielapp']], Stoebern::zerlegen('apps/0/spielapp'));
		self::assertSame(['themes', []], Stoebern::zerlegen('themes'));
		self::assertSame([], Pfad::teile(''));
	}

	public function testBlockStrom(): void {
		$teile = [random_bytes(100000), '', 'x', random_bytes(9000)];
		$h = BlockStrom::oeffnen(new \ArrayIterator($teile));
		self::assertSame(implode('', $teile), stream_get_contents($h));
		self::assertTrue(feof($h));
		fclose($h);
		$h = BlockStrom::oeffnen(new \ArrayIterator([]));
		self::assertSame('', stream_get_contents($h));
	}
}
