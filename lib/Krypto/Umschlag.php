<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

use OCA\Komplettsicherung\Ablage\AblageFehler;

/**
 * Verschlüsselt alles am Ziel, was kein Block ist: Pack-Verzeichnis, Index, Stand, Vormerkungen. Zweck und Name gehen in
 * die Prüfsumme ein; eine umbenannte oder untergeschobene Datei lässt sich nicht öffnen.
 */
final class Umschlag {
	public const PACK = 'pack';
	public const INDEX = 'index';
	public const STAND = 'stand';
	public const LOESCHEN = 'loeschen';
	public const SCHAEDEN = 'schaeden';
	public const BESITZER = 'besitzer';

	/** @var non-empty-string */
	private string $schluessel;

	public function __construct(Hauptschluessel $haupt) {
		$this->schluessel = $haupt->ableiten(Hauptschluessel::VERZEICHNISSE);
	}

	public function schliessen(string $zweck, string $name, string $klartext): string {
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(Kompression::packen($klartext, 6), self::zusatz($zweck, $name), $nonce, $this->schluessel);
	}

	/** @throws AblageFehler */
	public function oeffnen(string $zweck, string $name, string $daten, int $hoechstens): string {
		$n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if (strlen($daten) <= $n + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $zweck . '/' . $name);
		}
		$innen = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($daten, $n), self::zusatz($zweck, $name), substr($daten, 0, $n), $this->schluessel);
		$klartext = $innen === false ? null : Kompression::auspacken($innen, $hoechstens);
		if ($klartext === null) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $zweck . '/' . $name);
		}
		return $klartext;
	}

	private static function zusatz(string $zweck, string $name): string {
		return 'KS1|' . $zweck . '|' . $name;
	}

	/** @psalm-api */
	public function __debugInfo(): array {
		return [];
	}
}
