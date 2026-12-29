<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Liest eine Tabelle Zeile für Zeile: seitenweise nach dem Schlüssel, nie mit OFFSET. Ohne brauchbaren Schlüssel am Stück
 * über einen Zeiger (PostgreSQL) oder ungepuffert (MySQL, SQLite). So bleibt der Speicherbedarf klein, auch bei Tabellen
 * mit großen Inhalten.
 */
final class TabellenLeser {
	private const SEITE = 5000;
	/** So viele Bytes breiter Spalten höchstens auf einmal aus PostgreSQL, das ganze Seiten im Speicher hält */
	private const SEITE_BYTES = 16 * 1024 * 1024;

	/** @var list<int> Stellen der Schlüsselspalten */
	private array $schluessel = [];
	/** @var list<int> Textspalten und Binärspalten, bei denen SQLite die Art jedes Werts nennt */
	private array $gemischt = [];
	/** @var list<array{b?: string, z?: int, roh?: bool}>|null */
	private ?array $letzter = null;

	public function __construct(
		private Verbindung $db,
		private Tabelle $t,
		private string $ort,
	) {
		foreach ($t->schluessel() as $name) {
			foreach ($t->spalten as $i => $s) {
				if ($s->name === $name) {
					if ($db->art === Verbindung::SQLITE && $s->art === Spalte::DEZIMAL) {
						// Hier eine Gleitkommazahl: Sie vergleicht nicht verlässlich, die Tabelle wird am Stück gelesen
						$this->schluessel = [];
						break 2;
					}
					$this->schluessel[] = $i;
				}
			}
		}
		if ($db->art === Verbindung::SQLITE) {
			foreach ($t->spalten as $i => $s) {
				if (in_array($s->art, [Spalte::TEXT, Spalte::BINAER, Spalte::JSON, Spalte::FREMD], true)) {
					$this->gemischt[] = $i;
				}
			}
		}
	}

	/** Kann nach einer Unterbrechung hinter der letzten Zeile weitergelesen werden? */
	public function fortsetzbar(): bool {
		return $this->schluessel !== [];
	}

	/** @return list<array{b?: string, z?: int, roh?: bool}>|null Schlüssel der letzten gelieferten Zeile, passt in JSON */
	public function letzter(): ?array {
		return $this->letzter;
	}

	/**
	 * @param array<array-key, mixed>|null $nach Rückgabe von letzter() eines früheren Laufs
	 * @return \Generator<int, array{list<mixed>, array<int, bool>, array<int, bool>}> Werte, als Text und als Bytes
	 *                                                                                 abgelegte Stellen (SQLite)
	 */
	public function lesen(?array $nach = null): \Generator {
		$this->letzter = $nach === null ? null : $this->gelesen($nach);
		$auswahl = $this->auswahl();
		$von = ' FROM ' . $this->ort;
		if ($this->schluessel === []) {
			yield from $this->db->art === Verbindung::PGSQL
				? $this->zeiger('SELECT ' . $auswahl . $von)
				: $this->strom('SELECT ' . $auswahl . $von, []);
			return;
		}
		$namen = array_map(fn (int $i): string => $this->db->maskiert($this->t->spalten[$i]->name), $this->schluessel);
		$sortiert = ' ORDER BY ' . implode(', ', $namen) . ' LIMIT ';
		while (true) {
			$werte = [];
			$wo = $this->letzter === null ? '' : ' WHERE ' . $this->danach($namen, $this->letzter, $werte);
			$seite = $this->seite($von . $wo . $sortiert, $werte);
			$vorher = $this->letzter;
			$n = 0;
			foreach ($this->strom('SELECT ' . $auswahl . $von . $wo . $sortiert . $seite, $werte) as $zeile) {
				$n++;
				yield $zeile;
			}
			if ($n < $seite) {
				return;
			}
			if ($this->letzter === $vorher) {
				throw new DatenbankFehler(DatenbankFehler::ZEILENZAHL, $this->t->name);
			}
		}
	}

	private function auswahl(): string {
		$aus = [];
		foreach ($this->t->spalten as $s) {
			$m = $this->db->maskiert($s->name);
			$aus[] = match (true) {
				$this->db->art !== Verbindung::MYSQL => $m,
				// FLOAT kommt sonst auf sechs Stellen gerundet, BIT als Bytes
				str_starts_with($s->typ, 'float') => '(' . $m . ' + 0e0)',
				str_starts_with($s->typ, 'bit') => '(' . $m . ' + 0)',
				default => $m,
			};
		}
		foreach ($this->gemischt as $i) {
			$aus[] = 'typeof(' . $this->db->maskiert($this->t->spalten[$i]->name) . ')';
		}
		return implode(', ', $aus);
	}

	/**
	 * Bedingung „nach diesem Schlüssel“. Ausgeschrieben statt (a, b) > (?, ?), weil MySQL dafür keinen Index nimmt.
	 *
	 * @param list<string> $namen
	 * @param list<array{b?: string, z?: int, roh?: bool}> $letzter
	 * @param list<array{b?: string, z?: int, roh?: bool}> $werte
	 * @param-out list<array{b?: string, z?: int, roh?: bool}> $werte
	 */
	private function danach(array $namen, array $letzter, array &$werte): string {
		$oder = [];
		foreach ($namen as $i => $name) {
			$und = [];
			for ($j = 0; $j < $i; $j++) {
				$und[] = $namen[$j] . ' = ?';
				$werte[] = $letzter[$j];
			}
			$und[] = $name . ' > ?';
			$werte[] = $letzter[$i];
			$oder[] = '(' . implode(' AND ', $und) . ')';
		}
		return '(' . implode(' OR ', $oder) . ')';
	}

	/** @param list<array{b?: string, z?: int, roh?: bool}> $werte */
	private function binden(\PDOStatement $s, array $werte): void {
		foreach ($werte as $i => $w) {
			if (isset($w['z'])) {
				$s->bindValue($i + 1, $w['z'], \PDO::PARAM_INT);
			} else {
				$s->bindValue($i + 1, (string)base64_decode($w['b'] ?? '', true), $w['roh'] ?? false ? \PDO::PARAM_LOB : \PDO::PARAM_STR);
			}
		}
	}

	/**
	 * Zeilen je Seite. PostgreSQL liefert ganze Seiten in den Speicher, dort vorher nachsehen, wie breit die Zeilen sind.
	 *
	 * @param list<array{b?: string, z?: int, roh?: bool}> $werte
	 */
	private function seite(string $rest, array $werte): int {
		if ($this->db->art !== Verbindung::PGSQL) {
			return self::SEITE;
		}
		$breit = $this->breite();
		if ($breit === '') {
			return self::SEITE;
		}
		$s = $this->db->vorbereiten('SELECT max(g) FROM (SELECT ' . $breit . ' AS g' . $rest . self::SEITE . ') x', $this->t->name);
		try {
			$this->binden($s, $werte);
			$s->execute();
			$g = (int)$s->fetchColumn();
			$s->closeCursor();
		} catch (\PDOException $e) {
			throw Verbindung::fehler($e, $this->t->name);
		}
		return max(1, min(self::SEITE, intdiv(self::SEITE_BYTES, max(1, $g))));
	}

	/** Summe der Bytes aller breiten Spalten einer Zeile, ohne sie auszupacken */
	private function breite(): string {
		$aus = [];
		foreach ($this->t->spalten as $s) {
			if ($s->breit()) {
				$m = $this->db->maskiert($s->name);
				$aus[] = 'coalesce(' . (in_array($s->art, [Spalte::TEXT, Spalte::BINAER], true) ? 'octet_length(' . $m . ')' : 'pg_column_size(' . $m . ')') . '::bigint, 0)';
			}
		}
		return implode(' + ', $aus);
	}

	/**
	 * @param list<array{b?: string, z?: int, roh?: bool}> $werte
	 * @return \Generator<int, array{list<mixed>, array<int, bool>, array<int, bool>}>
	 */
	private function strom(string $sql, array $werte): \Generator {
		$this->db->ungepuffert(true);
		$s = $this->db->vorbereiten($sql, $this->t->name);
		try {
			$this->binden($s, $werte);
			$s->execute();
			while (($z = self::naechste($s)) !== null) {
				yield $this->zeile($z);
			}
		} catch (\PDOException $e) {
			throw Verbindung::fehler($e, $this->t->name);
		} finally {
			$s->closeCursor();
			$this->db->ungepuffert(false);
		}
	}

	/** @return list<mixed>|null */
	private static function naechste(\PDOStatement $s): ?array {
		/** @var mixed $z */
		$z = $s->fetch(\PDO::FETCH_NUM);
		return is_array($z) ? array_values($z) : null;
	}

	/**
	 * PostgreSQL ohne Schlüssel: Zeiger, braucht eine offene Transaktion
	 *
	 * @return \Generator<int, array{list<mixed>, array<int, bool>, array<int, bool>}>
	 */
	private function zeiger(string $sql): \Generator {
		$this->db->ausfuehren('DECLARE ks_zeiger NO SCROLL CURSOR FOR ' . $sql, [], $this->t->name);
		try {
			$je = $this->breite() === '' ? self::SEITE : 100;
			do {
				$n = 0;
				$s = $this->db->anfrage('FETCH FORWARD ' . $je . ' FROM ks_zeiger', [], $this->t->name);
				while (($z = self::naechste($s)) !== null) {
					$n++;
					yield $this->zeile($z);
				}
				$s->closeCursor();
			} while ($n > 0);
		} finally {
			$this->db->ausfuehren('CLOSE ks_zeiger', [], $this->t->name);
		}
	}

	/**
	 * @param list<mixed> $z
	 * @return array{list<mixed>, array<int, bool>, array<int, bool>}
	 */
	private function zeile(array $z): array {
		$alsText = [];
		$alsBytes = [];
		if ($this->gemischt !== []) {
			$n = count($this->t->spalten);
			foreach ($this->gemischt as $j => $i) {
				/** @var mixed $art */
				$art = $z[$n + $j] ?? null;
				if ($this->t->spalten[$i]->art === Spalte::BINAER) {
					if ($art === 'text') {
						$alsText[$i] = true;
					}
				} elseif ($art === 'blob') {
					$alsBytes[$i] = true;
				}
			}
			$z = array_slice($z, 0, $n);
		}
		if ($this->schluessel !== []) {
			$neu = [];
			foreach ($this->schluessel as $i) {
				/** @var mixed $w */
				$w = $z[$i] ?? null;
				if (is_resource($w)) {
					$z[$i] = $w = (string)stream_get_contents($w);
				}
				if (is_int($w) || is_bool($w)) {
					$neu[] = ['z' => (int)$w];
				} elseif (is_scalar($w)) {
					$roh = $this->t->spalten[$i]->art === Spalte::BINAER ? !isset($alsText[$i]) : isset($alsBytes[$i]);
					$neu[] = ['b' => base64_encode(is_float($w) ? Dezimalzahl::kurz($w) : (string)$w)] + ($roh ? ['roh' => true] : []);
				} else {
					throw new DatenbankFehler(DatenbankFehler::ZEILENZAHL, $this->t->name);
				}
			}
			$this->letzter = $neu;
		}
		return [array_values($z), $alsText, $alsBytes];
	}

	/**
	 * @param array<array-key, mixed> $nach
	 * @return list<array{b?: string, z?: int, roh?: bool}>
	 */
	private function gelesen(array $nach): array {
		$aus = [];
		/** @var mixed $w */
		foreach ($nach as $w) {
			if (!is_array($w)) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, 'stand');
			}
			$aus[] = isset($w['z']) ? ['z' => Feld::zahl($w, 'z')]
				: ['b' => Feld::text($w, 'b')] + (Feld::wahr($w, 'roh') ? ['roh' => true] : []);
		}
		if (count($aus) !== count($this->schluessel)) {
			throw new DatenbankFehler(DatenbankFehler::SCHEMA_WECHSELT, $this->t->name);
		}
		return $aus;
	}
}
