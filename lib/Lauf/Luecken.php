<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Db\Zeile;
use OCP\IDBConnection;

/**
 * Alles, was ein Lauf nicht (oder nicht sauber) sichern konnte. Steht während des Laufs in ks_lauf_luecke und am Ende
 * vollständig im Stand: Anzahl und Beispiele direkt, die ganze Liste in Blöcken.
 */
class Luecken {
	public const ORDNER_UNLESBAR = 'ordner_unlesbar';
	public const DATEI_UNLESBAR = 'datei_unlesbar';
	public const DATEI_ZU_GROSS = 'datei_zu_gross';
	public const KONFIGURATION_UNLESBAR = 'konfiguration_unlesbar';
	public const DATENBANK_FEHLT = 'datenbank_fehlt';
	/** Heimatordner eines Nutzers liegt außerhalb des Datenverzeichnisses */
	public const NUTZER_AUSSERHALB = 'nutzer_ausserhalb';
	/** Während der Sicherung gelöscht oder umbenannt */
	public const DATEI_WEG = 'datei_weg';
	/** Änderte sich bei jedem Versuch; gesichert ist der zuletzt gelesene Inhalt */
	public const DATEI_UNRUHIG = 'datei_unruhig';
	/** Bis zum Schluss wurde so viel verschoben, dass etwas zwischen zwei Ordnern fehlen kann */
	public const BEWEGUNG = 'bewegung';
	public const VERWEIS = 'verweis';
	public const SONDERDATEI = 'sonderdatei';
	public const EXTERNER_SPEICHER = 'externer_speicher';

	/** Damit gilt der Stand nicht als vollständig */
	private const SCHWER = [self::ORDNER_UNLESBAR, self::DATEI_UNLESBAR, self::DATEI_ZU_GROSS, self::KONFIGURATION_UNLESBAR, self::DATENBANK_FEHLT, self::NUTZER_AUSSERHALB];
	private const BEISPIELE = 10;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function merken(int $lauf, string $code, string $pfad): void {
		// Nach einem Abbruch kommt dieselbe Stelle noch einmal vorbei: je Lauf, Code und Pfad nur eine Zeile
		$this->db->insertIgnoreConflict('ks_lauf_luecke', ['lauf' => $lauf, 'hash' => hash('sha256', $code . "\0" . $pfad), 'code' => $code, 'pfad' => base64_encode($pfad)]);
	}

	/** Gibt es eine Lücke, wegen der dem Stand etwas fehlt? */
	public function schwer(int $lauf): bool {
		return Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_luecke WHERE lauf = ? AND code IN (' . implode(',', array_fill(0, count(self::SCHWER), '?')) . ') LIMIT 1', [(string)$lauf, ...self::SCHWER])) !== null;
	}

	/** @return list<array{code: string, zahl: int, beispiele: list<string>}> */
	public function hinweise(int $lauf): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT code, COUNT(*) AS zahl FROM *PREFIX*ks_lauf_luecke WHERE lauf = ? GROUP BY code ORDER BY code', [(string)$lauf])) as $z) {
			$code = Zeile::str($z, 'code');
			$beispiele = [];
			foreach (Zeile::alle($this->db->executeQuery('SELECT pfad FROM *PREFIX*ks_lauf_luecke WHERE lauf = ? AND code = ? ORDER BY id LIMIT ' . self::BEISPIELE, [(string)$lauf, $code])) as $b) {
				$beispiele[] = mb_scrub((string)base64_decode(Zeile::str($b, 'pfad'), true), 'UTF-8');
			}
			$aus[] = ['code' => $code, 'zahl' => Zeile::int($z, 'zahl'), 'beispiele' => $beispiele];
		}
		return $aus;
	}

	/**
	 * Vollständige Liste als Blöcke der Art „k“: je Zeile {"code":…,"pfad":base64}.
	 *
	 * @return array{zahl: int, bloecke: list<string>}
	 */
	public function ablegen(int $lauf, BlockSenke $senke): array {
		$nach = 0;
		$zahl = 0;
		$text = '';
		$bloecke = [];
		do {
			$zeilen = Zeile::alle($this->db->executeQuery('SELECT id, code, pfad FROM *PREFIX*ks_lauf_luecke WHERE lauf = ? AND id > ' . $nach . ' ORDER BY id LIMIT 1000', [(string)$lauf]));
			foreach ($zeilen as $z) {
				$nach = Zeile::int($z, 'id');
				$zahl++;
				$text .= json_encode(['code' => Zeile::str($z, 'code'), 'pfad' => Zeile::str($z, 'pfad')], JSON_THROW_ON_ERROR) . "\n";
				if (strlen($text) > 1048576) {
					$bloecke[] = $senke->ablegen('k', $text);
					$text = '';
				}
			}
		} while ($zeilen !== []);
		if ($text !== '') {
			$bloecke[] = $senke->ablegen('k', $text);
		}
		return ['zahl' => $zahl, 'bloecke' => $bloecke];
	}

	public function leeren(?int $lauf = null): void {
		if ($lauf === null) {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_luecke');
		} else {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_luecke WHERE lauf = ?', [$lauf]);
		}
	}
}
