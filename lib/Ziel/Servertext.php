<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Antworten fremder Server für die Anzeige kürzen und von Zugangsdaten befreien. */
final class Servertext {
	private const LAENGE = 300;

	/** @param list<string> $geheim Werte, die nie erscheinen dürfen */
	public static function saeubern(string $text, #[\SensitiveParameter] array $geheim = []): string {
		$text = mb_scrub($text, 'UTF-8');
		$muster = [];
		foreach ($geheim as $wert) {
			if ($wert !== '') {
				array_push($muster, $wert, rawurlencode($wert), base64_encode($wert));
			}
		}
		// längere zuerst, sonst bliebe von einem Wert, der einen anderen enthält, ein Stück stehen
		usort($muster, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
		$text = str_replace($muster, '***', $text);
		$text = strip_tags($text);
		$text = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', $text));
		return mb_strlen($text) > self::LAENGE ? mb_substr($text, 0, self::LAENGE) . '…' : $text;
	}

	/** Viele Protokolle haben für „voll“ keinen eigenen Code, nur einen Text. */
	public static function klingtVoll(string $text): bool {
		return preg_match('/quota|no space|disk[ _]full|disk is full|insufficient storage|out of space|storage (?:is )?full|failure writing to local file/i', $text) === 1;
	}
}
