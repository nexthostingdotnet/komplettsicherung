<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

use OCA\Komplettsicherung\Ablage\AblageFehler;

/**
 * Hauptschlüssel der Ablage (32 Byte Zufall). Benutzt werden nur daraus abgeleitete, getrennte Schlüssel. Er steht nie im
 * Log, nie in einer Fehlerspur und lässt sich nicht serialisieren.
 */
final class Hauptschluessel {
	public const BLOECKE = 1;
	public const VERZEICHNISSE = 2;
	public const KOPF = 3;
	/** Block-IDs: je Art ein eigener Schlüssel (10 + Stelle der Art), damit gleicher Inhalt verschiedener Art nie dieselbe ID hat */
	public const BLOCK_IDS = 10;

	private const LAENGE = SODIUM_CRYPTO_KDF_KEYBYTES;
	private const BEREICH = 'KSicherg';

	private function __construct(
		#[\SensitiveParameter]
		private string $bytes,
	) {
	}

	public static function erzeugen(): self {
		return new self(random_bytes(self::LAENGE));
	}

	public static function ausBytes(#[\SensitiveParameter] string $bytes): self {
		if (strlen($bytes) !== self::LAENGE) {
			throw new AblageFehler(AblageFehler::SCHLUESSEL);
		}
		return new self($bytes);
	}

	/** Nur für Schlüsselfächer und die verschlüsselte Ablage auf diesem Server. */
	public function bytes(): string {
		return $this->bytes;
	}

	/** @return non-empty-string 32 Byte */
	public function ableiten(int $nummer): string {
		$s = sodium_crypto_kdf_derive_from_key(32, $nummer, self::BEREICH, $this->bytes);
		return $s === '' ? throw new \LogicException('schluessel') : $s;
	}

	/** @psalm-api */
	public function __debugInfo(): array {
		return [];
	}

	/** @psalm-api */
	public function __serialize(): array {
		throw new \LogicException('nicht serialisierbar');
	}
}
