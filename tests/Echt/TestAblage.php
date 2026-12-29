<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Echt;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\BlockSenke;

/** Blöcke unverschlüsselt als Dateien in einem Ordner, nur für Tests */
final class TestAblage implements BlockSenke, BlockQuelle {
	public int $geschrieben = 0;
	public int $vorhanden = 0;

	public function __construct(
		private string $ordner,
	) {
		@mkdir($ordner, 0700, true);
	}

	#[\Override]
	public function ablegen(string $art, string $klartext): string {
		if (strlen($klartext) > BlockSenke::HOECHSTENS) {
			throw new \LogicException('Block zu groß');
		}
		$id = hash('sha256', $art . $klartext);
		$pfad = $this->pfad($art, $id);
		if (is_file($pfad)) {
			$this->vorhanden++;
		} else {
			@mkdir(dirname($pfad), 0700, true);
			file_put_contents($pfad, $klartext);
			$this->geschrieben++;
		}
		return $id;
	}

	#[\Override]
	public function holen(string $art, string $id): string {
		$b = @file_get_contents($this->pfad($art, $id));
		if ($b === false || hash('sha256', $art . $b) !== $id) {
			throw new AblageFehler('BLOCK_FEHLT');
		}
		return $b;
	}

	private function pfad(string $art, string $id): string {
		return $this->ordner . '/' . $art . '/' . substr($id, 0, 2) . '/' . $id;
	}
}
