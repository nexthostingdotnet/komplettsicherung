<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** XML fremder Server lesen: ohne Dokumenttyp (keine Entitäten), ohne Netz. */
final class Xml {
	public static function sicher(string $text): bool {
		return $text !== '' && stripos($text, '<!DOCTYPE') === false && stripos($text, '<!ENTITY') === false;
	}

	public static function lesen(string $text): ?\SimpleXMLElement {
		if (!self::sicher($text)) {
			return null;
		}
		$vorher = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($text, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
		libxml_clear_errors();
		libxml_use_internal_errors($vorher);
		return $xml === false ? null : $xml;
	}
}
