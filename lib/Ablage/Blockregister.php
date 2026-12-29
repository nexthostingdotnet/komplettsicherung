<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCP\IDBConnection;

/**
 * Örtliches Verzeichnis: welcher Block liegt in welchem Pack (ks_block, ks_lauf_pack), welche Index-Dateien sind geladen
 * (ks_lauf_index). Alles hier lässt sich aus dem Ziel neu aufbauen.
 */
class Blockregister {
	/** Pack in Ordnung */
	public const OK = 0;
	/** Datei fehlt am Ziel oder hat die falsche Größe */
	public const FEHLT = 1;
	/** Wird gerade gelöscht */
	public const WEG = 2;
	/** Inhalt beim Prüfen als beschädigt erkannt */
	public const BESCHAEDIGT = 3;

	/** Index-Datei geladen */
	public const INDEX_GELADEN = 0;
	/** ersetzt, wird am Ziel gelöscht */
	public const INDEX_WEG = 1;
	/** nicht lesbar */
	public const INDEX_UNLESBAR = 2;

	private const REIHE = 200;
	/** Damit beginnt nr bei einem umgepackten Pack; dahinter der Anfang vom Namen des neuen */
	private const NACHFOLGER = '>';
	/** Auch die, die gerade gelöscht werden sollen, siehe vormerken() */
	private const SCHADHAFT = 'zustand IN (' . self::FEHLT . ',' . self::BESCHAEDIGT . ') OR (zustand = ' . self::WEG . ' AND geprueft < 0)';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return array{pack: string, groesse: int, ab: int, laenge: int}|null Fundstelle, auch in beschädigten Packs */
	public function finden(string $id): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT p.name, p.groesse, b.ab, b.laenge FROM *PREFIX*ks_block b INNER JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id = ? AND p.zustand <> ' . self::WEG, [$id]));
		return $z === null ? null : ['pack' => Zeile::str($z, 'name'), 'groesse' => Zeile::int($z, 'groesse'), 'ab' => Zeile::int($z, 'ab'), 'laenge' => Zeile::int($z, 'laenge')];
	}

	/** Liegt der Block sicher in einem heilen Pack? */
	public function vorhanden(string $id): bool {
		$r = $this->db->executeQuery('SELECT b.ab FROM *PREFIX*ks_block b INNER JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id = ? AND p.zustand = ' . self::OK, [$id]);
		$da = $r->fetch() !== false;
		$r->closeCursor();
		return $da;
	}

	/**
	 * Trägt einen Pack mit seinen Blöcken ein, in einer Transaktion. Ist er schon da, ändert sich an den Blöcken nichts. Von einem schadhaften, der
	 * bisher nur dem Namen nach bekannt war (schadhaftMerken), gilt danach auch der Inhalt; schadhaft bleibt er.
	 *
	 * @param iterable<array{0: string, 1: string, 2: int, 3: int}> $bloecke Art, ID, Beginn, Länge
	 */
	public function packEintragen(string $name, int $groesse, ?string $nr, iterable $bloecke, bool $imIndex): void {
		$this->db->beginTransaction();
		try {
			$alt = Zeile::eine($this->db->executeQuery('SELECT id, im_index, groesse FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name]));
			if ($alt !== null) {
				// Eben hochgeladen fehlt er nicht mehr. Dass ein Index ihn nennt, sagt dagegen nichts darüber, ob er noch da ist
				$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET zustand = CASE WHEN zustand = ' . ($imIndex ? -1 : self::FEHLT) . ' THEN ' . self::OK . ' ELSE zustand END, im_index = ?, nr = COALESCE(nr, ?) WHERE id = ?',
					[$imIndex || Zeile::int($alt, 'im_index') === 1 ? 1 : 0, $nr, Zeile::int($alt, 'id')]);
			}
			if ($alt === null || Zeile::int($alt, 'groesse') === 0) {
				if ($alt === null) {
					$this->db->executeStatement('INSERT INTO *PREFIX*ks_lauf_pack (name, groesse, nr, zustand, im_index, vorgemerkt, gesehen, geprueft) VALUES (?, ?, ?, 0, ?, 0, 0, 0)',
						[$name, $groesse, $nr, $imIndex ? 1 : 0]);
				} else {
					$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET groesse = ? WHERE name = ?', [$groesse, $name]);
				}
				$pack = Zeile::int(Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name])) ?? [], 'id');
				$reihe = [];
				foreach ($bloecke as $b) {
					$reihe[$b[1]] = $b;
					if (count($reihe) >= self::REIHE) {
						$this->bloeckeEintragen($pack, $reihe, $alt === null);
						$reihe = [];
					}
				}
				$this->bloeckeEintragen($pack, $reihe, $alt === null);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * @param array<string, array{0: string, 1: string, 2: int, 3: int}> $reihe
	 * @param bool $ersetzt true = auch Blöcke, die bisher in einem anderen schadhaften Pack stehen, gelten jetzt hier
	 * @param bool $immer true = auch die aus einem heilen
	 */
	private function bloeckeEintragen(int $pack, array $reihe, bool $ersetzt = true, bool $immer = false): void {
		if ($reihe === []) {
			return;
		}
		$ids = array_map('strval', array_keys($reihe));
		$ersetzen = [];
		$marken = [];
		$r = $this->db->executeQuery('SELECT b.id, b.marke, p.zustand FROM *PREFIX*ks_block b LEFT JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id IN (' . self::platzhalter($ids) . ')', $ids);
		foreach (Zeile::alle($r) as $z) {
			$id = Zeile::str($z, 'id');
			$zustand = Zeile::intOderNull($z, 'zustand');
			if (!$immer && ($zustand === self::OK || (!$ersetzt && $zustand !== null))) {
				unset($reihe[$id]);
			} else {
				$ersetzen[] = $id;
				// Gebraucht bleibt gebraucht, sonst gälte der neue Ort beim Vormerken als überflüssig. Negativ: Was darunter liegt, ist nicht gesehen
				$marken[$id] = -abs(Zeile::int($z, 'marke'));
			}
		}
		if ($ersetzen !== []) {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_block WHERE id IN (' . self::platzhalter($ersetzen) . ')', $ersetzen);
		}
		if ($reihe === []) {
			return;
		}
		$werte = [];
		foreach ($reihe as $b) {
			array_push($werte, $b[1], $b[0], $b[2], $b[3], $marken[$b[1]] ?? 0);
		}
		$this->db->executeStatement('INSERT INTO *PREFIX*ks_block (id, art, pack, ab, laenge, marke) VALUES '
			. implode(',', array_fill(0, count($reihe), '(?,?,' . $pack . ',?,?,?)')), $werte);
	}

	/** Wurde der örtliche Pack mit dieser Nummer schon hochgeladen und eingetragen? */
	public function nrBekannt(string $nr): bool {
		return Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE nr = ?', [$nr])) !== null;
	}

	// ---- Aufräumen: Blöcke als gebraucht markieren

	/**
	 * Marke je bekanntem Block, und ob sein Pack in Ordnung ist. Unbekannte IDs kommen nicht vor.
	 *
	 * @param list<string> $ids
	 * @return array<string, array{marke: int, ok: bool}>
	 */
	public function marken(array $ids): array {
		$aus = [];
		foreach (array_chunk($ids, 500) as $teil) {
			$r = $this->db->executeQuery('SELECT b.id, b.marke, p.zustand FROM *PREFIX*ks_block b INNER JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE p.zustand <> ' . self::WEG . ' AND b.id IN (' . self::platzhalter($teil) . ')', $teil);
			while (($z = $r->fetch()) !== false) {
				$aus[Zeile::str($z, 'id')] = ['marke' => Zeile::int($z, 'marke'), 'ok' => Zeile::int($z, 'zustand') === self::OK];
			}
			$r->closeCursor();
		}
		return $aus;
	}

	/**
	 * Blöcke mit diesen Anfängen, aus jedem Pack höchstens einer. Nicht aus Packs, die gelöscht werden sollen.
	 *
	 * @param list<string> $anfaenge je 16 Zeichen
	 * @return list<string>
	 */
	public function jePackEiner(array $anfaenge): array {
		$aus = [];
		foreach ($anfaenge as $a) {
			$z = Zeile::eine($this->db->executeQuery('SELECT b.id, b.pack FROM *PREFIX*ks_block b INNER JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id BETWEEN ? AND ? AND p.zustand <> ' . self::WEG, [str_pad($a, 64, '0'), str_pad($a, 64, 'f')]));
			if ($z !== null) {
				$aus[Zeile::int($z, 'pack')] = Zeile::str($z, 'id');
			}
		}
		return array_values($aus);
	}

	/** @param list<string> $ids */
	public function markieren(array $ids, int $epoche): void {
		foreach (array_chunk($ids, 500) as $teil) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_block SET marke = ' . $epoche . ' WHERE id IN (' . self::platzhalter($teil) . ')', $teil);
		}
	}

	/**
	 * Vormerken nach vollständiger Markierung: Packs, aus denen kein Block mehr gebraucht wird, bekommen einen Zeitpunkt; wird
	 * wieder etwas gebraucht, verschwindet er. Packs, die lange genug vorgemerkt sind, gehen auf WEG; war einer schadhaft, steht das so lange
	 * negativ in geprueft.
	 *
	 * @param int $reifVor so lange vorgemerkt ist lange genug
	 * @param array{int, int} $umgepackt dasselbe für umgepackte Packs, die ab dem ersten und bis zum zweiten Zeitpunkt vorgemerkt wurden
	 * @return array{neu: int, zurueck: int, reif: int}
	 */
	public function vormerken(int $epoche, int $jetzt, int $reifVor, array $umgepackt = [0, 0]): array {
		$gebraucht = 'EXISTS (SELECT 1 FROM *PREFIX*ks_block b WHERE b.pack = *PREFIX*ks_lauf_pack.id AND (b.marke = ' . $epoche . ' OR b.marke = -' . $epoche . '))';
		$zurueck = $this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = 0 WHERE vorgemerkt > 0 AND zustand <> ' . self::WEG . ' AND ' . $gebraucht);
		// groesse 0: Von ihm ist nur bekannt, dass er schadhaft ist, nicht, was in ihm liegt
		$gebraucht = '(groesse = 0 OR ' . $gebraucht . ')';
		// Zeitpunkte in der Zukunft (Uhr stand falsch) beginnen neu
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = ' . $jetzt . ' WHERE vorgemerkt > ' . $jetzt);
		$reif = $this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET geprueft = CASE WHEN zustand = ' . self::OK . ' THEN geprueft ELSE -zustand END, zustand = ' . self::WEG . ' WHERE ' . self::reif($reifVor, $umgepackt) . ' AND zustand <> ' . self::WEG . ' AND NOT ' . $gebraucht);
		$neu = $this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = ' . $jetzt . ' WHERE vorgemerkt = 0 AND zustand <> ' . self::WEG . ' AND NOT ' . $gebraucht);
		return ['neu' => $neu, 'zurueck' => $zurueck, 'reif' => $reif];
	}

	/**
	 * Ein neuer Stand braucht, was schon vorgemerkt war: Die Vormerkung fällt sofort, nicht erst beim nächsten Aufräumen. Aufrufen, wenn der
	 * Stand mit dieser Epoche ganz durchgegangen ist und bevor er geschrieben wird.
	 */
	public function retten(int $epoche): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = 0 WHERE ' . self::zuRettende($epoche));
	}

	/** Gibt es für retten() etwas zu tun? Dann nennt die Liste der Vormerkungen am Ziel danach zu viel. */
	public function zuRetten(int $epoche): bool {
		return Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE ' . self::zuRettende($epoche) . ' LIMIT 1')) !== null;
	}

	private static function zuRettende(int $epoche): string {
		return 'vorgemerkt > 0 AND zustand <> ' . self::WEG . ' AND EXISTS (SELECT 1 FROM *PREFIX*ks_block b WHERE b.pack = *PREFIX*ks_lauf_pack.id AND b.marke IN (' . $epoche . ',-' . $epoche . '))';
	}

	/**
	 * Packs aus gescheiterten Sicherungen, die noch in keinem Index stehen und aus denen kein Stand etwas braucht. Der Index wird vor dem Stand
	 * geschrieben: Sie haben also nie zu einem gehört. nr hat nur, was diese Nextcloud selbst hochgeladen hat; was sie am Ziel vorfand oder was wieder
	 * gilt, kann zu einem gehört haben. Nur nach einem vollständigen Durchgang mit dieser Epoche.
	 *
	 * @return array<string, int> Name => Größe, neueste zuerst
	 */
	public function gescheiterte(int $epoche): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT name, groesse FROM *PREFIX*ks_lauf_pack WHERE im_index = 0 AND zustand = ' . self::OK . ' AND groesse > 0 AND nr IS NOT NULL AND nr NOT LIKE ?'
			. ' AND NOT EXISTS (SELECT 1 FROM *PREFIX*ks_block b WHERE b.pack = *PREFIX*ks_lauf_pack.id AND b.marke IN (' . $epoche . ',-' . $epoche . ')) ORDER BY id DESC', [self::NACHFOLGER . '%'])) as $z) {
			$aus[Zeile::str($z, 'name')] = Zeile::int($z, 'groesse');
		}
		return $aus;
	}

	/**
	 * Der nächste vorgemerkte Pack nach dieser Nummer.
	 *
	 * @param int|null $reifVor nur solche, deren Frist um ist; null = alle
	 * @param bool $leere true = auch die, in denen hier kein Block mehr gilt, vorgemerkt oder nicht
	 * @param bool $alle true = jeder, der noch da ist
	 * @return array{id: int, name: string, groesse: int, vorgemerkt: int, heil: bool, umgepackt: bool}|null
	 */
	public function vorgemerkterNach(int $id, ?int $reifVor, bool $leere = false, bool $alle = false): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT id, name, groesse, vorgemerkt, zustand, nr FROM *PREFIX*ks_lauf_pack WHERE id > ' . $id . ' AND ((vorgemerkt > 0'
			. ($reifVor === null ? '' : ' AND vorgemerkt <= ' . $reifVor) . ')' . ($leere ? ' OR (groesse > 0 AND NOT EXISTS (SELECT 1 FROM *PREFIX*ks_block b WHERE b.pack = *PREFIX*ks_lauf_pack.id))' : '') . ($alle ? ' OR groesse > 0' : '') . ') AND zustand IN (' . self::OK . ',' . self::BESCHAEDIGT . ') ORDER BY id LIMIT 1'));
		return $z === null ? null : ['id' => Zeile::int($z, 'id'), 'name' => Zeile::str($z, 'name'), 'groesse' => Zeile::int($z, 'groesse'), 'vorgemerkt' => Zeile::int($z, 'vorgemerkt'),
			'heil' => Zeile::int($z, 'zustand') === self::OK, 'umgepackt' => str_starts_with(Zeile::str($z, 'nr'), self::NACHFOLGER)];
	}

	/**
	 * Wo die Blöcke liegen und wie es um ihren Pack steht. Unbekannte IDs kommen nicht vor.
	 *
	 * @param list<string> $ids
	 * @return array<string, array{marke: int, pack: string, zustand: int, geprueft: int}>
	 */
	public function orte(array $ids): array {
		$aus = [];
		foreach (array_chunk($ids, 500) as $teil) {
			foreach (Zeile::alle($this->db->executeQuery('SELECT b.id, b.marke, p.name, p.zustand, p.geprueft FROM *PREFIX*ks_block b INNER JOIN *PREFIX*ks_lauf_pack p ON p.id = b.pack WHERE b.id IN (' . self::platzhalter($teil) . ')', $teil)) as $z) {
				$aus[Zeile::str($z, 'id')] = ['marke' => Zeile::int($z, 'marke'), 'pack' => Zeile::str($z, 'name'), 'zustand' => Zeile::int($z, 'zustand'), 'geprueft' => Zeile::int($z, 'geprueft')];
			}
		}
		return $aus;
	}

	/**
	 * Diese Blöcke liegen auch in diesem Pack, und nur hier sind sie noch heil: Ab jetzt gilt er wieder. Er kommt noch einmal in den Index,
	 * denn in der Zeile dort fehlen sie.
	 *
	 * @param list<array{0: string, 1: string, 2: int, 3: int}> $bloecke Art, ID, Beginn, Länge
	 * @param bool $immer auch wenn der andere Ort heil ist. Dann ist bekannt, dass sie gebraucht werden, und der Pack ist nicht länger vorgemerkt
	 */
	public function zurueckholen(string $name, array $bloecke, bool $immer = false): void {
		$z = Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name]));
		if ($z === null || $bloecke === []) {
			return;
		}
		$pack = Zeile::int($z, 'id');
		$this->db->beginTransaction();
		try {
			foreach (array_chunk($bloecke, self::REIHE) as $teil) {
				$reihe = [];
				foreach ($teil as $b) {
					$reihe[$b[1]] = $b;
				}
				$this->bloeckeEintragen($pack, $reihe, true, $immer);
			}
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET im_index = 0' . ($immer ? ', vorgemerkt = 0' : '') . ', nr = CASE WHEN nr LIKE ? THEN nr ELSE NULL END WHERE id = ' . $pack, [self::NACHFOLGER . '%']);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// ---- Umpacken

	/**
	 * Wie viel in jedem heilen Pack noch gebraucht wird, nach vollständiger Markierung. Packs ohne gebrauchten Block kommen nicht vor.
	 *
	 * Bei Millionen Blöcken zählt, was gelesen wird: Wie viele Zeilen gebraucht sind, steht im Index (pack, marke). Art und Länge stehen nur in
	 * der Zeile selbst, deshalb werden sie nur von den überflüssigen gelesen. Das Verzeichnis am Ende des Packs zählt mit zum Gebrauchten.
	 *
	 * @return \Generator<int, array{id: int, art: string, gut: int, alles: int}> art ist leer, wenn alles gebraucht wird
	 */
	public function nutzung(int $epoche): \Generator {
		$marken = '(' . $epoche . ',-' . $epoche . ')';
		$r = $this->db->executeQuery('SELECT p.id, p.groesse, COUNT(b.marke) AS alle, SUM(CASE WHEN b.marke IN ' . $marken . ' THEN 1 ELSE 0 END) AS gut '
			. 'FROM *PREFIX*ks_lauf_pack p INNER JOIN *PREFIX*ks_block b ON b.pack = p.id WHERE p.zustand = ' . self::OK . ' GROUP BY p.id, p.groesse');
		$teils = [];
		while (($z = $r->fetch()) !== false) {
			$gut = Zeile::int($z, 'gut');
			$id = Zeile::int($z, 'id');
			$groesse = Zeile::int($z, 'groesse');
			if ($gut === Zeile::int($z, 'alle')) {
				yield ['id' => $id, 'art' => '', 'gut' => $groesse, 'alles' => $groesse];
			} elseif ($gut > 0) {
				$teils[$id] = $groesse;
			}
		}
		$r->closeCursor();
		foreach (array_chunk($teils, 500, true) as $teil) {
			foreach (Zeile::alle($this->db->executeQuery('SELECT pack, MIN(art) AS art, SUM(laenge) AS weg FROM *PREFIX*ks_block WHERE pack IN (' . implode(',', array_keys($teil)) . ') AND marke NOT IN ' . $marken . ' GROUP BY pack')) as $z) {
				$id = Zeile::int($z, 'pack');
				yield ['id' => $id, 'art' => Zeile::str($z, 'art'), 'gut' => max(1, ($teil[$id] ?? 0) - Zeile::int($z, 'weg')), 'alles' => $teil[$id] ?? 0];
			}
		}
	}

	/** @return array{id: int, name: string, bloecke: list<array{0: string, 1: string, 2: int, 3: int}>}|null die gebrauchten Blöcke eines heilen Packs, nach Beginn sortiert */
	public function gebrauchtes(int $pack, int $epoche): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT name FROM *PREFIX*ks_lauf_pack WHERE id = ' . $pack . ' AND zustand = ' . self::OK));
		return $z === null ? null : ['id' => $pack, 'name' => Zeile::str($z, 'name'), 'bloecke' => $this->bloecke($pack, ' AND marke IN (' . $epoche . ',-' . $epoche . ')')];
	}

	/** @return list<array{0: string, 1: string, 2: int, 3: int}> */
	private function bloecke(int $pack, string $dazu = ''): array {
		$aus = [];
		$r = $this->db->executeQuery('SELECT art, id, ab, laenge FROM *PREFIX*ks_block WHERE pack = ' . $pack . $dazu . ' ORDER BY ab');
		while (($b = $r->fetch()) !== false) {
			$aus[] = [Zeile::str($b, 'art'), Zeile::str($b, 'id'), Zeile::int($b, 'ab'), Zeile::int($b, 'laenge')];
		}
		$r->closeCursor();
		return $aus;
	}

	/**
	 * Blöcke ziehen in einen neuen Pack um, der schon am Ziel liegt und geprüft ist. In einer Transaktion: Es gilt immer genau ein Ort. Die alten
	 * Packs merken sich in nr, wohin.
	 *
	 * @param list<array{0: string, 1: string, 2: int, 3: int}> $bloecke Art, ID und der Platz im neuen Pack
	 * @param list<int> $von nur Blöcke, die jetzt in diesen Packs liegen
	 */
	public function umziehen(string $name, int $groesse, array $bloecke, array $von): void {
		$this->db->beginTransaction();
		try {
			$this->db->executeStatement('INSERT INTO *PREFIX*ks_lauf_pack (name, groesse, nr, zustand, im_index, vorgemerkt, gesehen, geprueft) VALUES (?, ?, NULL, 0, 0, 0, 0, 0)', [$name, $groesse]);
			$pack = Zeile::int(Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name])) ?? [], 'id');
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET nr = ? WHERE id IN (' . implode(',', $von) . ')', [self::NACHFOLGER . substr($name, 0, 31)]);
			foreach (array_chunk($bloecke, self::REIHE) as $teil) {
				$ids = [];
				foreach ($teil as $b) {
					$ids[] = $b[1];
				}
				$marken = [];
				foreach (Zeile::alle($this->db->executeQuery('SELECT id, marke FROM *PREFIX*ks_block WHERE pack IN (' . implode(',', $von) . ') AND id IN (' . self::platzhalter($ids) . ')', $ids)) as $z) {
					$marken[Zeile::str($z, 'id')] = Zeile::int($z, 'marke');
				}
				$werte = [];
				$zeilen = [];
				foreach ($teil as $b) {
					if (isset($marken[$b[1]])) {
						array_push($werte, $b[1], $b[0], $b[2], $b[3]);
						$zeilen[] = '(?,?,' . $pack . ',?,?,' . $marken[$b[1]] . ')';
					}
				}
				if ($zeilen === []) {
					continue;
				}
				$ids = array_map('strval', array_keys($marken));
				$this->db->executeStatement('DELETE FROM *PREFIX*ks_block WHERE id IN (' . self::platzhalter($ids) . ')', $ids);
				$this->db->executeStatement('INSERT INTO *PREFIX*ks_block (id, art, pack, ab, laenge, marke) VALUES ' . implode(',', $zeilen), $werte);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Wohin das Umpacken den Inhalt dieses Packs gebracht hat, auch über mehrere Runden. Nötig, wenn sein eigenes Verzeichnis nicht mehr lesbar ist.
	 *
	 * @return list<array{pack: string, zustand: int, geprueft: int}>
	 */
	public function nachfolger(string $name): array {
		$aus = [];
		for ($i = 0; $i < 20; $i++) {
			$nr = Zeile::str(Zeile::eine($this->db->executeQuery('SELECT nr FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name])) ?? [], 'nr');
			if (!str_starts_with($nr, self::NACHFOLGER)) {
				break;
			}
			$z = Zeile::eine($this->db->executeQuery('SELECT name, zustand, geprueft FROM *PREFIX*ks_lauf_pack WHERE name LIKE ?', [substr($nr, 1) . '%']));
			if ($z === null) {
				break;
			}
			$name = Zeile::str($z, 'name');
			$aus[] = ['pack' => $name, 'zustand' => Zeile::int($z, 'zustand'), 'geprueft' => Zeile::int($z, 'geprueft')];
		}
		return $aus;
	}

	/**
	 * Packs aus dem Umpacken, in denen nach dem Zurücknehmen nichts mehr gilt: Alles aus ihnen liegt noch in den alten. Sie brauchen keine Frist.
	 */
	public function geleerteVormerken(int $jetzt): void {
		foreach ($this->geleerte() as $id) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = ' . $jetzt . ', zustand = ' . self::WEG . ' WHERE id = ' . $id);
		}
	}

	/** @return list<int> */
	public function geleerte(): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT DISTINCT nr FROM *PREFIX*ks_lauf_pack WHERE nr LIKE ?', [self::NACHFOLGER . '%'])) as $z) {
			foreach (Zeile::alle($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE name LIKE ? AND zustand = ' . self::OK
				. ' AND NOT EXISTS (SELECT 1 FROM *PREFIX*ks_block b WHERE b.pack = *PREFIX*ks_lauf_pack.id)', [substr(Zeile::str($z, 'nr'), 1) . '%'])) as $p) {
				$aus[] = Zeile::int($p, 'id');
			}
		}
		return $aus;
	}

	/** Warten alte Packs auf ihr Löschen, die schon vor diesem Zeitpunkt umgepackt wurden? */
	public function umgepacktesDa(int $vor): bool {
		return Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE nr LIKE ? AND vorgemerkt > 0 AND vorgemerkt < ' . $vor . ' AND zustand = ' . self::OK . ' LIMIT 1', [self::NACHFOLGER . '%'])) !== null;
	}

	/** @param array{int, int} $umgepackt */
	private static function reif(int $reifVor, array $umgepackt): string {
		return '((vorgemerkt > 0 AND vorgemerkt <= ' . $reifVor . ") OR (nr LIKE '" . self::NACHFOLGER . "%' AND vorgemerkt > 0 AND vorgemerkt >= " . $umgepackt[0] . ' AND vorgemerkt <= ' . $umgepackt[1] . '))';
	}

	/**
	 * Gibt es vorgemerkte Packs, deren Frist um ist?
	 *
	 * @param array{int, int} $umgepackt wie bei vormerken()
	 */
	public function reifeDa(int $reifVor, array $umgepackt = [0, 0]): bool {
		return Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE ' . self::reif($reifVor, $umgepackt) . ' LIMIT 1')) !== null;
	}

	/** @return \Generator<string, int> Name => vorgemerkt seit */
	public function vorgemerkte(): \Generator {
		yield from $this->packs('vorgemerkt > 0 AND zustand <> ' . self::WEG, 'vorgemerkt');
	}

	/** @return array<string, string> welche vorgemerkten Packs umgepackt wurden: Name => Vermerk für vormerkungLaden() */
	public function umgepackte(): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT name, nr FROM *PREFIX*ks_lauf_pack WHERE vorgemerkt > 0 AND nr LIKE ?', [self::NACHFOLGER . '%'])) as $z) {
			$aus[Zeile::str($z, 'name')] = Zeile::str($z, 'nr');
		}
		return $aus;
	}

	/** Vormerkung aus dem Ziel übernehmen (nach einem Neuaufbau). @param string $nach aus umgepackte(), leer = nicht umgepackt */
	public function vormerkungLaden(string $name, int $seit, string $nach = ''): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET vorgemerkt = ?, nr = COALESCE(nr, ?) WHERE name = ? AND vorgemerkt = 0',
			[$seit, preg_match('/\A' . self::NACHFOLGER . '[0-9a-f]{31}\z/', $nach) === 1 ? $nach : null, $name]);
	}

	/**
	 * Begonnenes Löschen zurücknehmen, bevor neu markiert wird. Die Vormerkung bleibt: Was wirklich keiner braucht, ist gleich wieder
	 * dran. Im neuen Index stehen diese Packs schon nicht mehr. Wer schadhaft war, ist es wieder.
	 */
	public function loeschenZuruecknehmen(): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET zustand = CASE WHEN geprueft < 0 THEN -geprueft ELSE ' . self::OK . ' END, geprueft = CASE WHEN geprueft < 0 THEN 0 ELSE geprueft END, im_index = 0,'
			. ' nr = CASE WHEN nr LIKE ? THEN nr ELSE NULL END WHERE zustand = ' . self::WEG, [self::NACHFOLGER . '%']);
	}

	/** Größe aller Packs, die am Ziel gelöscht werden sollen */
	public function mengeZuLoeschen(): int {
		return Zeile::int(Zeile::eine($this->db->executeQuery('SELECT SUM(groesse) AS bytes FROM *PREFIX*ks_lauf_pack WHERE zustand = ' . self::WEG)) ?? [], 'bytes');
	}

	/** @return array<string, int> bis zu 500 Packs, die am Ziel gelöscht werden sollen, mit ihrer Größe */
	public function zuLoeschen(): array {
		$aus = [];
		foreach ($this->packs('zustand = ' . self::WEG, 'groesse', 500) as $name => $groesse) {
			$aus[$name] = $groesse;
			if (count($aus) >= 500) {
				break;
			}
		}
		return $aus;
	}

	/** Pack und seine Blöcke vergessen (nachdem die Datei am Ziel weg ist) */
	public function packVergessen(string $name): void {
		$z = Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name]));
		if ($z === null) {
			return;
		}
		$id = Zeile::int($z, 'id');
		$this->db->beginTransaction();
		try {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_block WHERE pack = ' . $id);
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_pack WHERE id = ' . $id);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// ---- Index

	/**
	 * Packs für eine Index-Datei: alle, die noch in keinem Index stehen, oder (alle = true) alle, die bleiben. Was am Ziel fehlt,
	 * gehört nicht hinein; taucht es wieder auf, nennt der Pack seinen Inhalt selbst. Auch nicht, wovon nur bekannt ist, dass es schadhaft ist.
	 *
	 * @return \Generator<int, array{id: int, name: string, groesse: int, bloecke: list<array{0: string, 1: string, 2: int, 3: int}>}>
	 */
	public function fuerIndex(bool $alle, int $nachId = 0): \Generator {
		while (true) {
			$z = Zeile::eine($this->db->executeQuery('SELECT id, name, groesse FROM *PREFIX*ks_lauf_pack WHERE id > ' . $nachId . ' AND groesse > 0 AND zustand NOT IN (' . self::WEG . ',' . self::FEHLT . ')' . ($alle ? '' : ' AND im_index = 0') . ' ORDER BY id LIMIT 1'));
			if ($z === null) {
				return;
			}
			$nachId = Zeile::int($z, 'id');
			yield $nachId => ['id' => $nachId, 'name' => Zeile::str($z, 'name'), 'groesse' => Zeile::int($z, 'groesse'), 'bloecke' => $this->bloecke($nachId)];
		}
	}

	/**
	 * Eine Index-Datei liegt am Ziel: merken, und die Packs darin als „im Index“ kennzeichnen.
	 *
	 * @param list<int> $packs
	 */
	public function indexGeschrieben(string $name, array $packs): void {
		$this->db->beginTransaction();
		try {
			$this->indexMerken($name, self::INDEX_GELADEN);
			foreach (array_chunk($packs, 500) as $teil) {
				$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET im_index = 1 WHERE id IN (' . implode(',', $teil) . ')');
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function indexMerken(string $name, int $zustand): void {
		$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_index WHERE name = ?', [$name]);
		$this->db->executeStatement('INSERT INTO *PREFIX*ks_lauf_index (name, zustand) VALUES (?, ?)', [$name, $zustand]);
	}

	public function indexVergessen(string $name): void {
		$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_index WHERE name = ?', [$name]);
	}

	/** @return array<string, int> Name => Zustand */
	public function indexNamen(): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT name, zustand FROM *PREFIX*ks_lauf_index')) as $z) {
			$aus[Zeile::str($z, 'name')] = Zeile::int($z, 'zustand');
		}
		return $aus;
	}

	/** Alles vergessen, was aus Index-Dateien stammt. Eigene, noch nicht aufgenommene Packs bleiben, und die schadhaften: Davon steht im Index nichts. */
	public function indexVerwerfen(): void {
		$this->db->beginTransaction();
		try {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET im_index = 0 WHERE zustand IN (' . self::FEHLT . ',' . self::BESCHAEDIGT . ')');
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_block WHERE pack IN (SELECT id FROM *PREFIX*ks_lauf_pack WHERE im_index = 1)');
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_pack WHERE im_index = 1');
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_index');
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** Alles vergessen, weil es überholt sein kann, nur nicht, welche Packs schadhaft sind: Heil werden sie nicht mehr, und im Index steht es nicht. */
	public function neuAufbauen(): void {
		$this->db->beginTransaction();
		try {
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_block');
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_index');
			$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf_pack WHERE NOT (' . self::SCHADHAFT . ')');
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET zustand = CASE WHEN zustand = ' . self::WEG . ' THEN -geprueft ELSE zustand END, groesse = 0, nr = NULL, im_index = 0, vorgemerkt = 0, gesehen = 0, geprueft = 0');
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return array<string, int> Name => FEHLT oder BESCHAEDIGT, höchstens so viele */
	public function schadhafte(int $hoechstens): array {
		$aus = [];
		foreach (Zeile::alle($this->db->executeQuery('SELECT name, zustand, geprueft FROM *PREFIX*ks_lauf_pack WHERE ' . self::SCHADHAFT . ' ORDER BY id LIMIT ' . $hoechstens)) as $z) {
			$aus[Zeile::str($z, 'name')] = Zeile::int($z, 'zustand') === self::WEG ? -Zeile::int($z, 'geprueft') : Zeile::int($z, 'zustand');
		}
		return $aus;
	}

	/**
	 * Diese Packs sind schadhaft, sagt die Liste am Ziel. Was in ihnen liegt, trägt danach packEintragen() ein.
	 *
	 * @param array<string, int> $packs Name => FEHLT oder BESCHAEDIGT
	 */
	public function schadhaftMerken(array $packs): void {
		$this->db->beginTransaction();
		try {
			foreach (array_chunk($packs, 500, true) as $teil) {
				$namen = array_map('strval', array_keys($teil));
				foreach (Zeile::alle($this->db->executeQuery('SELECT name, zustand FROM *PREFIX*ks_lauf_pack WHERE name IN (' . self::platzhalter($namen) . ')', $namen)) as $z) {
					$name = Zeile::str($z, 'name');
					if (Zeile::int($z, 'zustand') === self::OK) {
						$this->packZustand($name, $teil[$name] ?? self::BESCHAEDIGT);
					}
					unset($teil[$name]);
				}
				foreach ($teil as $name => $zustand) {
					$this->db->executeStatement('INSERT INTO *PREFIX*ks_lauf_pack (name, groesse, nr, zustand, im_index, vorgemerkt, gesehen, geprueft) VALUES (?, 0, NULL, ?, 0, 0, 0, 0)', [$name, $zustand]);
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** Alles vergessen (anderes Ziel oder Entfernen der App) */
	public function leeren(): void {
		foreach (['ks_block', 'ks_lauf_pack', 'ks_lauf_index'] as $t) {
			$this->db->executeStatement('DELETE FROM *PREFIX*' . $t);
		}
	}

	// ---- Prüfen

	/**
	 * Vergleicht einen Teil der Auflistung am Ziel mit dem Verzeichnis und merkt sich, was gesehen wurde.
	 *
	 * @param array<string, int> $gelistet Pack-ID => Größe, höchstens ein paar hundert
	 * @return array{fremd: array<string, int>, falsch: list<string>, zurueck: bool} zurueck: einer, der fehlte, ist wieder da; fremd: auch, wovon nur bekannt ist, dass es schadhaft ist, denn sein Verzeichnis fehlt noch
	 */
	public function gesehen(array $gelistet, int $marke): array {
		$ids = array_map('strval', array_keys($gelistet));
		if ($ids === []) {
			return ['fremd' => [], 'falsch' => [], 'zurueck' => false];
		}
		$gut = [];
		$falsch = [];
		$namen = [];
		$zurueck = false;
		$r = $this->db->executeQuery('SELECT name, groesse, zustand FROM *PREFIX*ks_lauf_pack WHERE name IN (' . self::platzhalter($ids) . ')', $ids);
		foreach (Zeile::alle($r) as $z) {
			$name = Zeile::str($z, 'name');
			if (Zeile::int($z, 'groesse') === 0) {
				$namen[] = $name;
				continue;
			}
			if (($gelistet[$name] ?? -1) === Zeile::int($z, 'groesse')) {
				$gut[] = $name;
				$zurueck = $zurueck || Zeile::int($z, 'zustand') === self::FEHLT;
			} else {
				$falsch[] = $name;
			}
			unset($gelistet[$name]);
		}
		if ($gut !== []) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET gesehen = ' . $marke . ', zustand = CASE WHEN zustand = ' . self::FEHLT . ' THEN ' . self::OK . ' ELSE zustand END WHERE name IN (' . self::platzhalter($gut) . ')', $gut);
		}
		if ($namen !== []) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET gesehen = ' . $marke . ' WHERE name IN (' . self::platzhalter($namen) . ')', $namen);
		}
		return ['fremd' => $gelistet, 'falsch' => $falsch, 'zurueck' => $zurueck];
	}

	/** Die höchste Marke, die ein Pack trägt */
	public function letzteMarke(): int {
		return Zeile::int(Zeile::eine($this->db->executeQuery('SELECT MAX(gesehen) AS marke FROM *PREFIX*ks_lauf_pack')) ?? [], 'marke');
	}

	/** @return \Generator<string, int> Packs, die in der Auflistung nicht (richtig) vorkamen, mit ihrer Größe */
	public function ungesehen(int $marke): \Generator {
		yield from $this->packs('gesehen <> ' . $marke . ' AND zustand <> ' . self::WEG, 'groesse');
	}

	/** @return array{zustand: int, leer: bool, vorgemerkt: bool} leer = keiner braucht ihn, alles liegt inzwischen in anderen Packs. Vorgemerkt heißt das nicht: Taucht ein aufgegebenes Verzeichnis wieder auf, wird er doch gebraucht */
	public function packLage(string $name): array {
		$z = Zeile::eine($this->db->executeQuery('SELECT id, zustand, vorgemerkt FROM *PREFIX*ks_lauf_pack WHERE name = ?', [$name])) ?? [];
		return ['zustand' => Zeile::int($z, 'zustand'), 'vorgemerkt' => Zeile::int($z, 'vorgemerkt') > 0, 'leer' => Zeile::eine($this->db->executeQuery('SELECT id FROM *PREFIX*ks_block WHERE pack = ' . Zeile::int($z, 'id') . ' LIMIT 1')) === null];
	}

	/** Hat seit dieser Epoche ein Durchgang oder eine Sicherung etwas aus ihm gebraucht? Dann gilt er, auch wenn er noch vorgemerkt ist. */
	public function gebrauchtSeit(string $name, int $ab): bool {
		$ab = max(1, $ab);
		return Zeile::eine($this->db->executeQuery('SELECT p.id FROM *PREFIX*ks_lauf_pack p INNER JOIN *PREFIX*ks_block b ON b.pack = p.id WHERE p.name = ? AND (b.marke >= ' . $ab . ' OR b.marke <= -' . $ab . ') LIMIT 1', [$name])) !== null;
	}

	/**
	 * Teil einer Auflistung ohne die Packs, die das Register schon kennt.
	 *
	 * @param array<string, int> $gelistet Pack-ID => Größe, höchstens ein paar hundert
	 * @return array<string, int>
	 */
	public function unbekannte(array $gelistet): array {
		$ids = array_map('strval', array_keys($gelistet));
		if ($ids !== []) {
			foreach (Zeile::alle($this->db->executeQuery('SELECT name FROM *PREFIX*ks_lauf_pack WHERE name IN (' . self::platzhalter($ids) . ')', $ids)) as $z) {
				unset($gelistet[Zeile::str($z, 'name')]);
			}
		}
		return $gelistet;
	}

	public function packZustand(string $name, int $zustand): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET zustand = ? WHERE name = ?', [$zustand, $name]);
	}

	public function packGeprueft(string $name, int $zeit): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET geprueft = ? WHERE name = ?', [$zeit, $name]);
	}

	/** Ging die Uhr einmal vor, gälten diese Packs sonst bis dahin als geprüft */
	public function geprueftNichtNach(int $zeit): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf_pack SET geprueft = 0 WHERE geprueft > ?', [$zeit]);
	}

	/** Der Pack, dessen Inhalt am längsten nicht gelesen wurde (vor $vor); beschädigte werden wieder mit geprüft. */
	public function aeltesterUngeprueft(int $vor): ?string {
		$z = Zeile::eine($this->db->executeQuery('SELECT name FROM *PREFIX*ks_lauf_pack WHERE geprueft < ' . $vor . ' AND zustand IN (' . self::OK . ',' . self::BESCHAEDIGT . ') ORDER BY geprueft, id LIMIT 1'));
		return $z === null ? null : Zeile::str($z, 'name');
	}

	/** @return array{packs: int, bytes: int, defekt: int} */
	public function summe(): array {
		$z = Zeile::eine($this->db->executeQuery('SELECT COUNT(*) AS packs, SUM(groesse) AS bytes, SUM(CASE WHEN zustand IN (' . self::FEHLT . ',' . self::BESCHAEDIGT . ') THEN 1 ELSE 0 END) AS defekt FROM *PREFIX*ks_lauf_pack')) ?? [];
		return ['packs' => Zeile::int($z, 'packs'), 'bytes' => Zeile::int($z, 'bytes'), 'defekt' => Zeile::int($z, 'defekt')];
	}

	/**
	 * Packs seitenweise nach ID, damit der Aufrufer nebenbei ändern darf.
	 *
	 * @return \Generator<string, int> Name => Wert der Spalte
	 */
	private function packs(string $bedingung, string $spalte, int $seite = 1000): \Generator {
		$nach = 0;
		do {
			$zeilen = Zeile::alle($this->db->executeQuery('SELECT id, name, ' . $spalte . ' AS wert FROM *PREFIX*ks_lauf_pack WHERE id > ' . $nach . ' AND ' . $bedingung . ' ORDER BY id LIMIT ' . $seite));
			foreach ($zeilen as $z) {
				$nach = Zeile::int($z, 'id');
				yield Zeile::str($z, 'name') => Zeile::int($z, 'wert');
			}
		} while (count($zeilen) === $seite);
	}

	/** @param list<string> $werte */
	private static function platzhalter(array $werte): string {
		return implode(',', array_fill(0, count($werte), '?'));
	}
}
