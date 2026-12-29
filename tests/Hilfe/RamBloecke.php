<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\BlockSenke;

final class RamBloecke implements BlockQuelle, BlockSenke {
	/** @var array<string, string> */
	public array $bloecke = [];

	public function ablegen(string $art, string $klartext): string {
		$id = hash('sha256', $art . $klartext);
		$this->bloecke[$id] = $klartext;
		return $id;
	}

	public function holen(string $art, string $id): string {
		return $this->bloecke[$id] ?? throw new AblageFehler(AblageFehler::BLOCK_FEHLT, $id);
	}
}
