<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Krypto\Blockkrypto;
use OCA\Komplettsicherung\Krypto\Umschlag;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Aufbau eines Packs (Plan 2): Blöcke hintereinander, am Ende das verschlüsselte Verzeichnis und dessen Länge in 4 Byte
 * (höchstes Byte zuerst). Der Name ist BLAKE2b-256 über das verschlüsselte Verzeichnis, und darin steht die Prüfsumme aller Blöcke.
 * So zeigt schon das Verzeichnis allein, ob es zu diesem Pack gehört: Ein echtes, an fremde Daten gehängtes fiele sonst erst beim
 * Lesen des ganzen Packs auf.
 */
final class PackDatei {
	/** Größer wird ein Pack nur, wenn sein letzter Block darüber hinausgeht */
	private const ZIEL = 16777216;
	private const ZIEL_MINDESTENS = 1048576;
	private const VIELE = 2000;
	/** … oder ab so vielen Blöcken, damit Verzeichnis und Speicherbedarf klein bleiben */
	public const BLOECKE = 20000;
	/** Größer wird kein Pack, der von uns stammt */
	public const HOECHSTENS = 33554432;
	private const VERZEICHNIS_HOECHSTENS = 8388608;

	/**
	 * Ab dieser Größe wird ein Pack abgeschlossen. In einer kleinen Ablage sind sie kleiner: Zum Umpacken muss am vollen Ziel ein ganzer noch hinpassen,
	 * und was in halb gebrauchten steckt, soll nur ein kleiner Teil von ihr sein.
	 *
	 * @param int $bestand Größe aller Packs
	 */
	public static function ziel(int $bestand): int {
		return max(self::ZIEL_MINDESTENS, min(self::ZIEL, intdiv($bestand, self::VIELE)));
	}

	/**
	 * Ende eines Packs und sein Name.
	 *
	 * @param string $inhalt alle Blöcke hintereinander
	 * @param list<array{0: string, 1: string, 2: int, 3: int}> $bloecke Art, ID, Beginn, Länge
	 * @return array{id: string, schluss: string}
	 */
	public static function schluss(Ablage $ablage, string $inhalt, array $bloecke): array {
		$v = $ablage->verschliessen(Umschlag::PACK, '', json_encode(['h' => self::summe($inhalt), 'b' => $bloecke], JSON_THROW_ON_ERROR));
		return ['id' => self::summe($v), 'schluss' => $v . pack('N', strlen($v))];
	}

	/**
	 * Verzeichnis eines Packs am Ziel lesen (für den Neuaufbau ohne Index).
	 *
	 * @return list<array{0: string, 1: string, 2: int, 3: int}>
	 * @throws AblageFehler BESCHAEDIGT, auch bei fremden Dateien
	 * @throws ZielFehler
	 */
	public static function verzeichnisLesen(Ablage $ablage, string $packId, int $groesse): array {
		if ($groesse < 5 || $groesse > self::HOECHSTENS) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId));
		}
		$laenge = self::zahl($ablage->ziel->lesenTeil(Namen::pack($packId), $groesse - 4, 4));
		if ($laenge < 1 || $laenge > $groesse - 4 || $laenge > self::VERZEICHNIS_HOECHSTENS) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId));
		}
		return self::verzeichnis($ablage, $packId, $ablage->ziel->lesenTeil(Namen::pack($packId), $groesse - 4 - $laenge, $laenge), $groesse - 4 - $laenge)['bloecke'];
	}

	/**
	 * Ganzen Pack prüfen: Das Verzeichnis passt zum Namen, die Blöcke passen zum Verzeichnis.
	 *
	 * @throws AblageFehler|ZielFehler
	 */
	public static function pruefen(Ablage $ablage, string $packId): void {
		$inhalt = $ablage->lesen(Namen::pack($packId), self::HOECHSTENS);
		$ende = strlen($inhalt) - 4;
		$laenge = $ende > 0 ? self::zahl(substr($inhalt, -4)) : 0;
		if ($laenge < 1 || $laenge > $ende) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId));
		}
		$summe = self::verzeichnis($ablage, $packId, substr($inhalt, $ende - $laenge, $laenge), $ende - $laenge)['summe'];
		if (!hash_equals($summe, self::summe(substr($inhalt, 0, $ende - $laenge)))) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId));
		}
	}

	/** @return array{summe: string, bloecke: list<array{0: string, 1: string, 2: int, 3: int}>} */
	private static function verzeichnis(Ablage $ablage, string $packId, string $daten, int $ende): array {
		if (!hash_equals($packId, self::summe($daten))) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId));
		}
		$d = Zeile::ausJson($ablage->oeffnen(Umschlag::PACK, '', $daten, 4 * self::VERZEICHNIS_HOECHSTENS), 5);
		return ['summe' => Zeile::str($d, 'h'), 'bloecke' => self::bloeckePruefen(Zeile::feld($d, 'b'), $ende)
			?? throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::pack($packId))];
	}

	private static function summe(string $daten): string {
		return bin2hex(sodium_crypto_generichash($daten, '', 32));
	}

	/**
	 * Liste [Art, ID, Beginn, Länge] prüfen: gültige Arten und IDs, alles innerhalb des Packs.
	 *
	 * @param array<array-key, mixed> $liste
	 * @return list<array{0: string, 1: string, 2: int, 3: int}>|null
	 */
	public static function bloeckePruefen(array $liste, int $ende): ?array {
		$aus = [];
		/** @var mixed $b */
		foreach ($liste as $b) {
			if (!is_array($b) || count($b) !== 4) {
				return null;
			}
			$art = $b[0] ?? null;
			$id = $b[1] ?? null;
			$ab = $b[2] ?? null;
			$laenge = $b[3] ?? null;
			if (!is_string($art) || !in_array($art, Blockkrypto::ARTEN, true) || !is_string($id) || !Namen::istId($id)
				|| !is_int($ab) || !is_int($laenge) || $ab < 0 || $laenge < Blockkrypto::ZUSCHLAG
				|| $laenge > BlockSenke::HOECHSTENS + Blockkrypto::ZUSCHLAG || $ab + $laenge > $ende) {
				return null;
			}
			$aus[] = [$art, $id, $ab, $laenge];
		}
		return $aus;
	}

	private static function zahl(string $vier): int {
		$z = unpack('N', $vier);
		return $z === false ? 0 : Zeile::int($z, '1');
	}
}
