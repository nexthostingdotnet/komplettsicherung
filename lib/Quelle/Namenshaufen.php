<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

/**
 * Kleinster Name zuerst, zum Mischen sortierter Stücke.
 *
 * @extends \SplMinHeap<array{0: string, 1: int}>
 */
final class Namenshaufen extends \SplMinHeap {
	/**
	 * @param array{0: string, 1: int} $value1
	 * @param array{0: string, 1: int} $value2
	 */
	#[\Override]
	protected function compare($value1, $value2): int {
		return strcmp($value2[0], $value1[0]);
	}
}
