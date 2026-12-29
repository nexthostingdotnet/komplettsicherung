<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\BlockSenke;

/**
 * Blöcke ver- und entschlüsseln (Plan 2). Aufbau eines Blocks am Ziel: 24 Byte Nonce, dann XChaCha20-Poly1305 über
 * 1 Byte Kompression + Inhalt. Zusatzdaten sind Format, Art und ID: ein vertauschter Block fällt beim Entschlüsseln auf.
 */
final class Blockkrypto {
	public const ARTEN = ['d', 'b', 't', 's', 'k'];
	/** Nonce, Prüfsumme und Kompressions-Byte */
	public const ZUSCHLAG = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES + 1;

	/** @var non-empty-string */
	private string $schluessel;
	/** @var array<string, non-empty-string> */
	private array $idSchluessel = [];

	public function __construct(Hauptschluessel $haupt) {
		$this->schluessel = $haupt->ableiten(Hauptschluessel::BLOECKE);
		foreach (self::ARTEN as $i => $art) {
			$this->idSchluessel[$art] = $haupt->ableiten(Hauptschluessel::BLOCK_IDS + $i);
		}
	}

	/** Block-ID: BLAKE2b-256 mit Schlüssel über den Klartext, 64 Hex-Zeichen */
	public function id(string $art, string $klartext): string {
		$k = $this->idSchluessel[$art] ?? null;
		if ($k === null) {
			throw new \InvalidArgumentException('art');
		}
		return bin2hex(sodium_crypto_generichash($klartext, $k, 32));
	}

	public function verschluesseln(string $art, string $id, string $klartext): string {
		if (strlen($klartext) > BlockSenke::HOECHSTENS) {
			throw new \InvalidArgumentException('block_zu_gross');
		}
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(Kompression::packen($klartext), self::zusatz($art, $id), $nonce, $this->schluessel);
	}

	/** @throws AblageFehler */
	public function entschluesseln(string $art, string $id, string $daten): string {
		$n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$laenge = strlen($daten);
		if ($laenge < self::ZUSCHLAG || $laenge > BlockSenke::HOECHSTENS + self::ZUSCHLAG) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $id);
		}
		$innen = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($daten, $n), self::zusatz($art, $id), substr($daten, 0, $n), $this->schluessel);
		if ($innen === false) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $id);
		}
		$klartext = Kompression::auspacken($innen, BlockSenke::HOECHSTENS);
		unset($innen);
		if ($klartext === null || !hash_equals($id, $this->id($art, $klartext))) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $id);
		}
		return $klartext;
	}

	private static function zusatz(string $art, string $id): string {
		return 'KS1|block|' . $art . '|' . $id;
	}

	/** @psalm-api */
	public function __debugInfo(): array {
		return [];
	}
}
