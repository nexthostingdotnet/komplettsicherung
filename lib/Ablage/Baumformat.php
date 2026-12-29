<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;

/**
 * Format der Verzeichnis-Blöcke (Art „b“): erste Zeile ein Kopf, dann JSON-Zeilen.
 *  {"ks":"baum"}            Einträge eines Verzeichnisses, sortiert nach Bytes des Namens
 *  {"ks":"baum","teile":n}  großes Verzeichnis: Block-IDs der Teile
 *  {"ks":"liste"}           Block-IDs einer großen Datei
 *
 * Kurzschlüssel eines Eintrags: n Name (x = base64, wenn kein UTF-8), a Art, g Größe, m mtime, c ctime, i Inode, r Rechte,
 * b Datenblöcke, l Listenblöcke, t Baum, z Zahl der Dateien darunter, v Verweisziel, u unsicher (nächstes Mal neu lesen).
 *
 * @psalm-type Eintrag = array{name: string, art: 'datei'|'ordner'|'link', groesse: int, mtime: int, ctime: int, inode: int, rechte: int, bloecke: list<string>, listen: list<string>, baum: ?string, zahl: int, verweis: ?string, unsicher: bool}
 */
final class Baumformat {
	/** So viele Block-IDs stehen höchstens direkt im Eintrag (4 GiB), darüber in Listenblöcken */
	public const DIREKT = 1024;
	/** Block-IDs je Listenblock */
	public const JE_LISTE = 16384;
	/** Größte Datei: 1 Mio. Blöcke = knapp 4 TB */
	public const LISTEN_HOECHSTENS = 61;

	/** @param Eintrag $e */
	public static function zeile(array $e): string {
		$d = self::text('n', 'x', $e['name']);
		$d['a'] = ['datei' => 'd', 'ordner' => 'o', 'link' => 'l'][$e['art']];
		$d['m'] = $e['mtime'];
		$d['c'] = $e['ctime'];
		$d['r'] = $e['rechte'];
		$d['g'] = $e['groesse'];
		if ($e['art'] === 'datei') {
			$d['i'] = $e['inode'];
			if ($e['listen'] !== []) {
				$d['l'] = $e['listen'];
			} else {
				$d['b'] = $e['bloecke'];
			}
		} elseif ($e['art'] === 'ordner') {
			$d['t'] = $e['baum'];
			$d['z'] = $e['zahl'];
		} else {
			$d += self::text('v', 'w', $e['verweis'] ?? '');
		}
		if ($e['unsicher']) {
			$d['u'] = 1;
		}
		return json_encode($d, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	}

	/**
	 * @return Eintrag
	 * @throws AblageFehler
	 */
	public static function lesen(string $zeile, string $stelle): array {
		$d = Zeile::ausJson($zeile, 4);
		$art = match ($d['a'] ?? null) {
			'd' => 'datei',
			'o' => 'ordner',
			'l' => 'link',
			default => null,
		};
		if ($art === null) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $stelle);
		}
		$name = self::textLesen($d, 'n', 'x');
		$baum = Zeile::str($d, 't');
		if ($name === null || !self::nameErlaubt($name) || ($art === 'ordner' && !Namen::istId($baum))) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $stelle);
		}
		return [
			'name' => $name,
			'art' => $art,
			'groesse' => self::zahl($d, 'g'),
			'mtime' => self::zahl($d, 'm'),
			'ctime' => self::zahl($d, 'c'),
			'inode' => self::zahl($d, 'i'),
			'rechte' => self::zahl($d, 'r') & 07777,
			'bloecke' => self::ids($d['b'] ?? [], $stelle),
			'listen' => self::ids($d['l'] ?? [], $stelle),
			'baum' => $art === 'ordner' ? $baum : null,
			'zahl' => self::zahl($d, 'z'),
			'verweis' => $art === 'link' ? self::textLesen($d, 'v', 'w') : null,
			'unsicher' => ($d['u'] ?? 0) === 1,
		];
	}

	/** Ein einzelner Name, kein Pfad. Gilt beim Schreiben wie beim Zurückholen. */
	public static function nameErlaubt(string $name): bool {
		return $name !== '' && $name !== '.' && $name !== '..' && strpbrk($name, "/\0") === false && strlen($name) <= 4096;
	}

	/** @param 'baum'|'liste' $art */
	public static function kopf(string $art, int $teile = 0): string {
		return json_encode($teile > 0 ? ['ks' => $art, 'teile' => $teile] : ['ks' => $art], JSON_THROW_ON_ERROR) . "\n";
	}

	/**
	 * Zeilen eines Blocks ohne den Kopf, ohne den ganzen Block noch einmal zu kopieren.
	 *
	 * @param 'baum'|'liste' $art
	 * @return array{teile: int, zeilen: \Generator<int, string>}
	 * @throws AblageFehler
	 */
	public static function zerlegen(string $block, string $art, string $stelle): array {
		$ende = strpos($block, "\n");
		$kopf = $ende === false ? null : json_decode(substr($block, 0, $ende), true, 3);
		$teile = is_array($kopf) ? ($kopf['teile'] ?? 0) : null;
		if (!is_array($kopf) || ($kopf['ks'] ?? null) !== $art || !is_int($teile) || $teile < 0) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $stelle);
		}
		return ['teile' => $teile, 'zeilen' => self::zeilen($block, (int)$ende + 1)];
	}

	/** @return \Generator<int, string> */
	private static function zeilen(string $block, int $ab): \Generator {
		$n = strlen($block);
		while ($ab < $n) {
			$ende = strpos($block, "\n", $ab);
			$ende = $ende === false ? $n : $ende;
			yield substr($block, $ab, $ende - $ab);
			$ab = $ende + 1;
		}
	}

	/** @return list<string> */
	private static function ids(mixed $v, string $stelle): array {
		if (!is_array($v)) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, $stelle);
		}
		$aus = [];
		/** @var mixed $id */
		foreach ($v as $id) {
			if (!is_string($id) || !Namen::istId($id)) {
				throw new AblageFehler(AblageFehler::BESCHAEDIGT, $stelle);
			}
			$aus[] = $id;
		}
		return $aus;
	}

	/** @return array<string, mixed> */
	private static function text(string $klar, string $kodiert, string $wert): array {
		return preg_match('//u', $wert) === 1 ? [$klar => $wert] : [$kodiert => base64_encode($wert)];
	}

	/** @param array<array-key, mixed> $d */
	private static function textLesen(array $d, string $klar, string $kodiert): ?string {
		/** @var mixed $v */
		$v = $d[$klar] ?? null;
		if (is_string($v)) {
			return $v;
		}
		/** @var mixed $k */
		$k = $d[$kodiert] ?? null;
		$w = is_string($k) ? base64_decode($k, true) : false;
		return $w === false ? null : $w;
	}

	/** @param array<array-key, mixed> $d */
	private static function zahl(array $d, string $k): int {
		/** @var mixed $v */
		$v = $d[$k] ?? null;
		return is_int($v) ? $v : 0;
	}
}
