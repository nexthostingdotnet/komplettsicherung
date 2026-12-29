<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Dateien;

/**
 * Lesbarer Datenstrom über die Blöcke einer Datei, damit Nextcloud sie schreiben kann, ohne dass sie ganz in den Speicher muss.
 *
 * @psalm-api PHP ruft die Methoden selbst auf
 */
final class BlockStrom {
	private const PROTOKOLL = 'komplettsicherung';

	/** @var resource|null von PHP gesetzt */
	public $context;
	/** @var \Iterator<mixed, string>|null */
	private ?\Iterator $bloecke = null;
	private string $rest = '';
	private int $ab = 0;
	private int $gelesen = 0;

	/**
	 * @param \Iterator<mixed, string> $bloecke Klartext der Blöcke in Reihenfolge
	 * @return resource
	 */
	public static function oeffnen(\Iterator $bloecke) {
		if (!in_array(self::PROTOKOLL, stream_get_wrappers(), true)) {
			stream_wrapper_register(self::PROTOKOLL, self::class);
		}
		$h = fopen(self::PROTOKOLL . '://datei', 'rb', false, stream_context_create([self::PROTOKOLL => ['bloecke' => $bloecke]]));
		if ($h === false) {
			throw new \RuntimeException('strom');
		}
		return $h;
	}

	/** @psalm-suppress UnusedParam */
	public function stream_open(string $pfad, string $modus, int $optionen, ?string &$geoeffnet): bool {
		if ($this->context === null) {
			return false;
		}
		/** @var mixed $b */
		$b = stream_context_get_options($this->context)[self::PROTOKOLL]['bloecke'] ?? null;
		if (!$b instanceof \Iterator) {
			return false;
		}
		/** @var \Iterator<mixed, string> $b */
		$this->bloecke = $b;
		return true;
	}

	public function stream_read(int $menge): string {
		while ($this->ab >= strlen($this->rest) && $this->bloecke !== null && $this->bloecke->valid()) {
			$this->rest = $this->bloecke->current();
			$this->ab = 0;
			$this->bloecke->next();
		}
		$aus = substr($this->rest, $this->ab, $menge);
		$this->ab += strlen($aus);
		$this->gelesen += strlen($aus);
		return $aus;
	}

	public function stream_eof(): bool {
		return $this->ab >= strlen($this->rest) && ($this->bloecke === null || !$this->bloecke->valid());
	}

	public function stream_tell(): int {
		return $this->gelesen;
	}

	/** @return array<array-key, int> */
	public function stream_stat(): array {
		return [];
	}

	public function stream_close(): void {
		$this->bloecke = null;
		$this->rest = '';
	}
}
