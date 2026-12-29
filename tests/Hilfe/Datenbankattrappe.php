<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Lauf\DatenbankQuelle;
use OCA\Komplettsicherung\Lauf\Zeitbudget;

/** Liefert den Inhalt von Kerntest::$dbInhalt in zwei Schritten. */
final class Datenbankattrappe implements DatenbankQuelle {
	public function __construct(
		private Kerntest $test,
	) {
	}

	public function schritt(BlockSenke $senke, array $stand, Zeitbudget $budget): array {
		if ($stand === []) {
			return ['fertig' => false, 'stand' => ['schema' => $senke->ablegen('s', 'CREATE TABLE x')], 'ergebnis' => null, 'genau' => false];
		}
		return ['fertig' => true, 'stand' => [], 'ergebnis' => ['schema' => $stand['schema'], 'tabellen' => [['name' => 'x', 'bloecke' => [$senke->ablegen('t', $this->test->dbInhalt)]]]], 'genau' => true];
	}
}
