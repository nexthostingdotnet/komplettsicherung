<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Db\Zeile;
use OCP\IDBConnection;

/**
 * Dateien, die sich beim Lesen verändert haben (ks_lauf_nach).
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class Nachliste {
	public const OFFEN = 0;
	public const WEG = 2;
	/** Stabil gelesen; die Runde kommt dazu */
	private const GUT = 10;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function merken(int $lauf, string $wurzel, string $pfad): void {
		$this->db->insertIgnoreConflict('ks_lauf_nach', ['lauf' => $lauf, 'hash' => hash('sha256', $wurzel . "\0" . $pfad), 'wurzel' => $wurzel, 'pfad' => base64_encode($pfad), 'zustand' => self::OFFEN]);
	}

	/**
	 * Nächste Datei, die in dieser Runde zu lesen ist. Eine, die in derselben Runde schon als gelesen gilt, obwohl sie hinter dem
	 * Zwischenstand liegt, stammt aus einem abgebrochenen Prozess: Ihre Blöcke sind nicht gesichert, sie kommt noch einmal dran.
	 *
	 * @return array{id: int, wurzel: string, pfad: string}|null
	 */
	public function naechste(int $lauf, int $nachId, int $runde): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT id, wurzel, pfad FROM *PREFIX*ks_lauf_nach WHERE lauf = ? AND zustand IN (' . self::OFFEN . ',' . (self::GUT + $runde) . ') AND id > ' . $nachId . ' ORDER BY id LIMIT 1', [(string)$lauf]));
		return $z === null ? null : ['id' => Zeile::int($z, 'id'), 'wurzel' => Zeile::str($z, 'wurzel'), 'pfad' => (string)base64_decode(Zeile::str($z, 'pfad'), true)];
	}

	/** @param Eintrag $eintrag */
	public function gelesen(int $id, int $runde, array $eintrag): void {
		$this->ergebnis($id, self::GUT + $runde, $eintrag);
	}

	/** @param Eintrag|null $eintrag */
	public function ergebnis(int $id, int $zustand, ?array $eintrag): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_nach SET zustand = ?, eintrag = ? WHERE id = ?', [$zustand, $eintrag === null ? null : trim(Baumformat::zeile($eintrag)), $id]);
	}

	/**
	 * Erneut gelesene Dateien, aus denen der Baum geflickt wird.
	 *
	 * @return list<array{id: int, wurzel: string, pfad: string, zustand: int, eintrag: ?Eintrag}>
	 */
	public function ergebnisse(int $lauf, int $nachId, int $zahl): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT id, wurzel, pfad, zustand, eintrag FROM *PREFIX*ks_lauf_nach WHERE lauf = ? AND id > ' . $nachId . ' ORDER BY id LIMIT ' . $zahl, [(string)$lauf])) as $z) {
			$e = Zeile::str($z, 'eintrag');
			$aus[] = ['id' => Zeile::int($z, 'id'), 'wurzel' => Zeile::str($z, 'wurzel'), 'pfad' => (string)base64_decode(Zeile::str($z, 'pfad'), true),
				'zustand' => Zeile::int($z, 'zustand'), 'eintrag' => $e === '' ? null : Baumformat::lesen($e, 'nachliste')];
		}
		return $aus;
	}

	public function leeren(?int $lauf = null): void {
		if ($lauf === null) {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_nach');
		} else {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_nach WHERE lauf = ?', [$lauf]);
		}
	}
}
