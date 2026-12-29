<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Krypto;

/**
 * Notfallschlüssel: 160 Bit Zufall als Crockford-Base32, acht Fünfergruppen. In jeder Gruppe stehen vier Zeichen Schlüssel
 * und ein Prüfzeichen über GF(32), in das die Nummer der Gruppe eingeht. So fällt jedes einzelne falsche Zeichen,
 * jeder Dreher unter den vier Zeichen und jede vertauschte Gruppe auf, und die Oberfläche kann sagen, welche Gruppe nicht stimmt.
 */
final class Notfallschluessel {
	public const GRUPPEN = 8;
	private const BYTES = 20;
	private const ZEICHEN = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** @param non-empty-string $bytes */
	private function __construct(
		#[\SensitiveParameter]
		private string $bytes,
	) {
	}

	public static function erzeugen(): self {
		return new self(random_bytes(self::BYTES));
	}

	/** null = Tippfehler; welche Gruppe, sagt falscheGruppen(). */
	public static function lesen(#[\SensitiveParameter] string $eingabe): ?self {
		$werte = self::werte($eingabe);
		if ($werte === null || count($werte) !== self::GRUPPEN * 5 || self::falscheGruppen($eingabe) !== []) {
			return null;
		}
		$bytes = '';
		$puffer = 0;
		$bits = 0;
		foreach ($werte as $i => $w) {
			if ($i % 5 === 4) {
				continue;
			}
			$puffer = (($puffer << 5) | $w) & 0xFFFF;
			$bits += 5;
			if ($bits >= 8) {
				$bits -= 8;
				$bytes .= chr(($puffer >> $bits) & 0xFF);
			}
		}
		return $bytes === '' ? null : new self($bytes);
	}

	/**
	 * Nummern (ab 1) der Gruppen, deren Prüfzeichen nicht passt. Leer auch dann, wenn die Länge nicht stimmt.
	 *
	 * @return list<int>
	 */
	public static function falscheGruppen(#[\SensitiveParameter] string $eingabe): array {
		$werte = self::werte($eingabe);
		if ($werte === null) {
			return [];
		}
		$aus = [];
		foreach (array_chunk($werte, 5) as $nr => $g) {
			if (count($g) === 5 && self::pruefwert($nr, array_slice($g, 0, 4)) !== $g[4]) {
				$aus[] = $nr + 1;
			}
		}
		return $aus;
	}

	/** Einheitliche Schreibweise einer Gruppe zum Vergleichen, null bei unzulässigen Zeichen. */
	public static function gruppe(#[\SensitiveParameter] string $eingabe): ?string {
		$werte = self::werte($eingabe);
		if ($werte === null || count($werte) !== 5) {
			return null;
		}
		return implode('', array_map(static fn (int $w): string => self::ZEICHEN[$w & 31], $werte));
	}

	/** Acht Gruppen mit Bindestrich, z. B. zum Drucken */
	public function text(): string {
		return implode('-', $this->gruppen());
	}

	/** @return list<string> */
	public function gruppen(): array {
		$werte = [];
		$puffer = 0;
		$bits = 0;
		foreach (str_split($this->bytes) as $b) {
			$puffer = (($puffer << 8) | ord($b)) & 0xFFFF;
			$bits += 8;
			while ($bits >= 5) {
				$bits -= 5;
				$werte[] = ($puffer >> $bits) & 31;
			}
		}
		$aus = [];
		foreach (array_chunk($werte, 4) as $nr => $g) {
			$g[] = self::pruefwert($nr, $g);
			$aus[] = implode('', array_map(static fn (int $w): string => self::ZEICHEN[$w & 31], $g));
		}
		return $aus;
	}

	/**
	 * Schlüssel für das Fach. Der Notfallschlüssel hat 160 Bit Zufall, ein langsames Verfahren wie Argon2 bringt hier nichts.
	 *
	 * @return string 32 Byte
	 */
	public function fachschluessel(string $ablageId, string $salz): string {
		return sodium_crypto_generichash('KS1|notfall|' . $ablageId . '|' . $salz, $this->bytes, 32);
	}

	/** @psalm-api */
	public function __debugInfo(): array {
		return [];
	}

	/** @return list<int>|null */
	private static function werte(#[\SensitiveParameter] string $eingabe): ?array {
		$roh = strtr(strtoupper(preg_replace('/[\s\-]+/', '', $eingabe) ?? ''), ['O' => '0', 'I' => '1', 'L' => '1']);
		$aus = [];
		if ($roh === '') {
			return $aus;
		}
		foreach (str_split($roh) as $z) {
			$w = strpos(self::ZEICHEN, $z);
			if ($w === false) {
				return null;
			}
			$aus[] = $w;
		}
		return $aus;
	}

	/** @param list<int> $vier */
	private static function pruefwert(int $nummer, array $vier): int {
		// Horner über GF(32) mit x^5+x^2+1: jede Stelle hat einen anderen Faktor ungleich 0
		$p = 0;
		foreach ($vier as $w) {
			$p = self::mal2($p ^ $w);
		}
		return ($p ^ ($nummer & 31)) & 31;
	}

	private static function mal2(int $a): int {
		$a <<= 1;
		return ($a & 32) !== 0 ? $a ^ 0b100101 : $a;
	}
}
