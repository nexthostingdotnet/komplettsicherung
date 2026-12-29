<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Lauf\DatenbankQuelle;
use OCA\Komplettsicherung\Lauf\Zeitbudget;

/** Nur für Tests: 60 immer gleiche Blöcke zu 1 MiB statt eines Dumps, damit der Zustand „datenbank“ dauert. */
class DatenbankSicherung implements DatenbankQuelle {
	public function schritt(BlockSenke $senke, array $stand, Zeitbudget $budget): array {
		$nr = (int)($stand['nr'] ?? 0);
		$ids = $stand['ids'] ?? [];
		mt_srand($nr);
		$block = '';
		for ($i = 0; $i < 262144; $i++) {
			$block .= pack('V', mt_rand());
		}
		$ids[] = $senke->ablegen('t', $block);
		$fertig = $nr >= 59;
		return ['fertig' => $fertig, 'stand' => ['nr' => $nr + 1, 'ids' => $ids], 'ergebnis' => $fertig ? ['bloecke' => $ids] : null, 'genau' => true];
	}
}
