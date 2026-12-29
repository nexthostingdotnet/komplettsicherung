<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/** Namen am Ziel (Plan 2). Nur was hier erkannt wird, liest oder löscht die App. */
final class Namen {
	public const KOPF = 'kopf.json';
	public const SPERRE = 'sperre.json';
	public const PACKS = 'packs';
	public const INDEX = 'index';
	public const STAENDE = 'staende';
	public const LOESCHEN = 'loeschen';
	public const SCHAEDEN = 'schaeden';
	public const RESERVE = 'reserve';

	/** Zufällige ID. Mit Zeit beginnt sie so, dass spätere hinter früheren stehen. */
	public static function neueId(?int $zeit = null): string {
		return $zeit === null ? bin2hex(random_bytes(32)) : sprintf('%010x', max(0, $zeit)) . bin2hex(random_bytes(27));
	}

	/**
	 * Wie neueId() mit Zeit, aber auf jeden Fall hinter diesen
	 *
	 * @param list<string> $ids
	 */
	public static function neueIdNach(int $zeit, array $ids): string {
		return self::neueId($ids === [] ? $zeit : max($zeit, (int)hexdec(self::zeitTeil(max($ids))) + 1));
	}

	/** Der Teil, an dem mit derselben Zeit erzeugte IDs gleich sind */
	public static function zeitTeil(string $id): string {
		return substr($id, 0, 10);
	}

	public static function istId(string $id): bool {
		return preg_match('/\A[0-9a-f]{64}\z/', $id) === 1;
	}

	public static function pack(string $id): string {
		return self::PACKS . '/' . substr($id, 0, 2) . '/' . $id;
	}

	/** Pack-ID aus dem Namen am Ziel, null = keine Datei von uns */
	public static function packId(string $name): ?string {
		if (preg_match('#\Apacks/([0-9a-f]{2})/([0-9a-f]{64})\z#', $name, $m) !== 1 || !str_starts_with($m[2], $m[1])) {
			return null;
		}
		return $m[2];
	}

	/** ID einer Datei direkt unter index/, loeschen/ oder schaeden/ */
	public static function idUnter(string $ordner, string $name): ?string {
		$id = str_starts_with($name, $ordner . '/') ? substr($name, strlen($ordner) + 1) : '';
		return self::istId($id) ? $id : null;
	}

	public static function neuerStand(int $zeit): string {
		return gmdate('YmdHis', $zeit) . '-' . self::neueId();
	}

	public static function istStand(string $stand): bool {
		return self::standZeit($stand) !== null;
	}

	/** Zeitpunkt aus dem Namen eines Stands */
	public static function standZeit(string $stand): ?int {
		if (preg_match('/\A(\d{14})-[0-9a-f]{64}\z/', $stand, $m) !== 1) {
			return null;
		}
		$z = \DateTimeImmutable::createFromFormat('!YmdHis', $m[1], new \DateTimeZone('UTC'));
		return $z !== false && $z->format('YmdHis') === $m[1] ? $z->getTimestamp() : null;
	}
}
