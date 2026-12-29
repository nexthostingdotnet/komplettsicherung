<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;

/**
 * Baut den Baum eines Verzeichnisses. Große Verzeichnisse werden in Teile zu rund 128 KiB bis 512 KiB geschnitten. Die
 * Schnittstelle hängt am Namen, nicht an der Stelle: Kommt eine Datei dazu, ändert sich ein Teil und nicht alle dahinter.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
final class BaumSchreiber {
	private const AB = 131072;
	private const HOECHSTENS = 524288;

	/** @var list<string> */
	private array $teile = [];
	private string $zeilen = '';
	private ?string $letzter = null;

	public function __construct(
		private BlockSenke $senke,
	) {
	}

	/** @param Eintrag $e */
	public function hinzu(array $e): void {
		if ($this->letzter !== null && strcmp($e['name'], $this->letzter) <= 0) {
			throw new \LogicException('reihenfolge');
		}
		$this->letzter = $e['name'];
		$this->zeilen .= Baumformat::zeile($e);
		$n = strlen($this->zeilen);
		if ($n >= self::HOECHSTENS || ($n >= self::AB && crc32($e['name']) % 16 === 0)) {
			$this->schneiden();
		}
	}

	/** @return string ID des Baums */
	public function fertig(): string {
		if ($this->teile === []) {
			return $this->senke->ablegen('b', Baumformat::kopf('baum') . $this->zeilen);
		}
		if ($this->zeilen !== '') {
			$this->schneiden();
		}
		return $this->senke->ablegen('b', Baumformat::kopf('baum', count($this->teile)) . implode("\n", $this->teile) . "\n");
	}

	/** @return array<string, mixed> */
	public function stand(): array {
		return ['teile' => $this->teile, 'zeilen' => $this->zeilen, 'letzter' => $this->letzter === null ? null : base64_encode($this->letzter)];
	}

	/** @param array<array-key, mixed> $stand */
	public static function aus(BlockSenke $senke, array $stand): self {
		$b = new self($senke);
		$b->teile = Zeile::texte($stand, 'teile');
		$b->zeilen = Zeile::str($stand, 'zeilen');
		$l = Zeile::strOderNull($stand, 'letzter');
		$b->letzter = $l === null ? null : (string)base64_decode($l, true);
		return $b;
	}

	private function schneiden(): void {
		// Ein Eintrag mit 1024 Block-IDs hat 70 KB, ein Teil bleibt also immer weit unter der Blockgrenze
		$this->teile[] = $this->senke->ablegen('b', Baumformat::kopf('baum') . $this->zeilen);
		$this->zeilen = '';
	}
}
