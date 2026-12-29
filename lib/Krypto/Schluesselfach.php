<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Db\Zeile;

/**
 * Ein Fach in kopf.json: der Hauptschlüssel, verschlüsselt mit dem Notfallschlüssel oder einem Passwort (Argon2id).
 * kopf.json ist Klartext und kann am Ziel verändert werden. Deshalb gelten für die Argon2-Werte feste Grenzen in beide
 * Richtungen, und alle Werte des Fachs gehen in die Prüfsumme ein.
 */
final class Schluesselfach {
	public const NOTFALL = 'notfall';
	public const PASSWORT = 'passwort';

	public const SPEICHER = 268435456;
	public const DURCHGAENGE = 3;
	/** Höchstens das Doppelte unserer Werte: Ein manipuliertes Fach soll weder den Speicher füllen noch den Server lange beschäftigen */
	public const SPEICHER_HOECHSTENS = 2 * self::SPEICHER;
	public const DURCHGAENGE_HOECHSTENS = 2 * self::DURCHGAENGE;

	/**
	 * @param self::NOTFALL|self::PASSWORT $art
	 */
	private function __construct(
		private string $art,
		private string $salz,
		private int $speicher,
		private int $durchgaenge,
		private string $huelle,
	) {
	}

	public static function mitNotfall(Notfallschluessel $notfall, Hauptschluessel $haupt, string $ablageId): self {
		$salz = random_bytes(16);
		return self::verschliessen(self::NOTFALL, $salz, 0, 0, $notfall->fachschluessel($ablageId, $salz), $haupt, $ablageId);
	}

	public static function mitPasswort(#[\SensitiveParameter] string $passwort, Hauptschluessel $haupt, string $ablageId): self {
		$salz = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
		$kek = self::argon($passwort, $salz, self::SPEICHER, self::DURCHGAENGE);
		return self::verschliessen(self::PASSWORT, $salz, self::SPEICHER, self::DURCHGAENGE, $kek, $haupt, $ablageId);
	}

	/**
	 * @param array<array-key, mixed> $d
	 * @throws AblageFehler
	 */
	public static function ausArray(array $d): self {
		$art = $d['art'] ?? null;
		$salz = base64_decode(Zeile::str($d, 'salz'), true);
		$huelle = base64_decode(Zeile::str($d, 'huelle'), true);
		$speicher = $d['speicher'] ?? 0;
		$durchgaenge = $d['durchgaenge'] ?? 0;
		if (($art !== self::NOTFALL && $art !== self::PASSWORT) || $salz === false || strlen($salz) !== 16 || $huelle === false
			|| strlen($huelle) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES + 32
			|| !is_int($speicher) || !is_int($durchgaenge)) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, 'kopf.json');
		}
		if ($art === self::PASSWORT && ($speicher < self::SPEICHER || $speicher > self::SPEICHER_HOECHSTENS
			|| $durchgaenge < self::DURCHGAENGE || $durchgaenge > self::DURCHGAENGE_HOECHSTENS)) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, 'kopf.json');
		}
		return new self($art, $salz, $speicher, $durchgaenge, $huelle);
	}

	/** @return array<string, string|int> */
	public function alsArray(): array {
		$d = ['art' => $this->art, 'salz' => base64_encode($this->salz), 'huelle' => base64_encode($this->huelle)];
		if ($this->art === self::PASSWORT) {
			$d['speicher'] = $this->speicher;
			$d['durchgaenge'] = $this->durchgaenge;
		}
		return $d;
	}

	public function art(): string {
		return $this->art;
	}

	/** @throws AblageFehler SCHLUESSEL, wenn das Geheimnis nicht passt */
	public function oeffnen(#[\SensitiveParameter] Notfallschluessel|string $geheim, string $ablageId): Hauptschluessel {
		if ($this->art === self::NOTFALL && $geheim instanceof Notfallschluessel) {
			$kek = $geheim->fachschluessel($ablageId, $this->salz);
		} elseif ($this->art === self::PASSWORT && is_string($geheim)) {
			$kek = self::argon($geheim, $this->salz, $this->speicher, $this->durchgaenge);
		} else {
			throw new AblageFehler(AblageFehler::SCHLUESSEL);
		}
		$n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$haupt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($this->huelle, $n),
			self::zusatz($this->art, $this->salz, $this->speicher, $this->durchgaenge, $ablageId), substr($this->huelle, 0, $n), $kek);
		if ($haupt === false) {
			throw new AblageFehler(AblageFehler::SCHLUESSEL);
		}
		return Hauptschluessel::ausBytes($haupt);
	}

	/** @param self::NOTFALL|self::PASSWORT $art */
	private static function verschliessen(string $art, string $salz, int $speicher, int $durchgaenge, #[\SensitiveParameter] string $kek, Hauptschluessel $haupt, string $ablageId): self {
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$huelle = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($haupt->bytes(), self::zusatz($art, $salz, $speicher, $durchgaenge, $ablageId), $nonce, $kek);
		return new self($art, $salz, $speicher, $durchgaenge, $huelle);
	}

	private static function argon(#[\SensitiveParameter] string $passwort, string $salz, int $speicher, int $durchgaenge): string {
		return sodium_crypto_pwhash(32, $passwort, $salz, $durchgaenge, $speicher, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
	}

	private static function zusatz(string $art, string $salz, int $speicher, int $durchgaenge, string $ablageId): string {
		return implode('|', ['KS1', 'fach', $art, bin2hex($salz), $speicher, $durchgaenge, $ablageId]);
	}
}
