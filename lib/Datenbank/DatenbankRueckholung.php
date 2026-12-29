<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockQuelle;

/**
 * Spielt einen Dump in neue Tabellen ein und prüft ihn dort: Zeilenzahl und Prüfsumme jeder Tabelle, aus der Datenbank
 * zurückgelesen. Die laufende Datenbank ändert sich dabei nicht (siehe Einspielort).
 *
 * Kommt der Dump von einer anderen Datenbankart, gilt für jede Tabelle, die es auf dieser Nextcloud mit denselben Spalten
 * schon gibt, deren Aufbau; nur unbekannte Tabellen werden übersetzt. Spalten ohne Entsprechung führen zum Abbruch, einzelne
 * Werte ohne genaue Entsprechung nicht: Sie werden angepasst und je Tabelle gemeldet (siehe Umsetzung).
 */
final class DatenbankRueckholung {
	private const JE_BEFEHL = 500;
	private const PLATZHALTER = 30000;
	private const BYTES_JE_BEFEHL = 4 * 1024 * 1024;

	/** @var list<array{art: string, tabelle: string}> */
	private array $hinweise = [];

	/**
	 * @param array<string, Tabelle> $vorlagen jetziger Aufbau dieser Nextcloud, Name => Tabelle; nur bei anderer Datenbankart genutzt
	 * @param list<string> $schonFertig Tabellen, die ein früherer, abgebrochener Lauf schon geprüft hat
	 * @param callable(string, array<string, int>): void $fertig wird nach jeder geprüften Tabelle gerufen, mit den Spalten, in denen Werte
	 *                                                           nicht genau zu übernehmen waren, und deren Zahl
	 * @return array<string, list<Fremdschluessel>> Fremdschlüssel, die erst nach dem Umschalten angelegt werden können
	 * @throws DatenbankFehler
	 */
	public function einspielen(BlockQuelle $quelle, Dump $dump, Einspielort $ort, array $vorlagen, array $schonFertig, callable $fertig): array {
		$this->hinweise = [];
		$db = $ort->oeffnen();
		$db->gleitgenau();
		$gleich = $dump->art === $db->art;
		$bau = SchemaBau::fuer($db, $gleich);
		$fremd = [];
		// Erst alles bauen: Was sich nicht übertragen lässt, fällt so vor der ersten Zeile auf
		$plaene = [];
		foreach ($dump->tabellen as $name => $t) {
			$ziel = $gleich ? $t : self::vorlage($t, $vorlagen[$name] ?? null);
			$wo = $ort->ort($db, $name);
			$plaene[$name] = [$ziel, $wo, $bau->anlegen($ziel, $wo, $dump->inhalte[$name]['zeilen']), $bau->indexe($ziel, $wo)];
			if ($ziel->fremdschluessel !== []) {
				$fremd[$name] = $ziel->fremdschluessel;
			}
		}
		foreach ($dump->tabellen as $name => $t) {
			[$ziel, $wo, $anlegen, $indexe] = $plaene[$name];
			if (in_array($name, $schonFertig, true)) {
				continue;
			}
			$db->ausfuehren('DROP TABLE IF EXISTS ' . $wo, [], $name);
			foreach ($anlegen as $sql) {
				$db->ausfuehren($sql, [], $name);
			}
			$umsetzung = $gleich ? null : new Umsetzung($t, self::umsortiert($t, $ziel), $db->art, $dump->art);
			$summe = $this->fuellen($quelle, $db, $bau, $t, $ziel, $wo, $dump->inhalte[$name], $umsetzung);
			foreach ($indexe as $sql) {
				$db->ausfuehren($sql, [], $name);
			}
			$this->zaehler($db, $bau, $ziel, $wo, $ort->name($name), $t->naechster);
			$this->pruefen($db, $t, $ziel, $wo, $dump->inhalte[$name]['zeilen'], $summe);
			$fertig($name, $umsetzung?->angepasst() ?? []);
		}
		if ($db->art === Verbindung::PGSQL) {
			foreach ($fremd as $name => $liste) {
				foreach ($liste as $f) {
					if ($db->wert("SELECT 1 FROM pg_constraint WHERE contype = 'f' AND conrelid = ?::regclass AND conname = ?", [$ort->ort($db, $name), $f->name]) === null) {
						$db->ausfuehren($bau->fremdschluessel($f, $ort->ort($db, $name), $ort->ort($db, $f->ziel)), [], $name);
					}
				}
			}
		}
		$this->hinweise = $bau->hinweise();
		$ort->abschliessen($db);
		return $ort->fremdschluesselDanach() ? $fremd : [];
	}

	/** @return list<array{art: string, tabelle: string}> */
	public function hinweise(): array {
		return $this->hinweise;
	}

	/** Aufbau dieser Nextcloud, wenn die Tabelle dieselben Spalten hat, sonst der aus der Sicherung */
	private static function vorlage(Tabelle $t, ?Tabelle $hier): Tabelle {
		$namen = static function (Tabelle $x): array {
			$n = array_map(static fn (Spalte $s): string => strtolower($s->name), $x->spalten);
			sort($n);
			return $n;
		};
		if ($hier === null || $namen($t) !== $namen($hier)) {
			return $t;
		}
		// Ältere Installationen haben Spalten, die leer sein durften und heute Pflicht sind
		$pk = array_map(strtolower(...), $hier->primaer()?->namen() ?? []);
		$leer = [];
		foreach ($t->spalten as $s) {
			$leer[strtolower($s->name)] = $s->nullErlaubt && !in_array(strtolower($s->name), $pk, true);
		}
		return $hier->mitSpalten(array_map(static fn (Spalte $s): Spalte => $leer[strtolower($s->name)] ? $s->mitNull() : $s, $hier->spalten));
	}

	/**
	 * Tabelle mit den Spalten des Ziels in der Reihenfolge der Sicherung: so stehen die Werte in den Blöcken
	 */
	private static function umsortiert(Tabelle $t, Tabelle $ziel): Tabelle {
		$spalten = [];
		foreach ($t->spalten as $s) {
			foreach ($ziel->spalten as $z) {
				if (strcasecmp($z->name, $s->name) === 0) {
					$spalten[] = $z;
				}
			}
		}
		return new Tabelle($t->name, $spalten, $ziel->indexe);
	}

	/**
	 * @param array{zeilen: int, pruefsumme: string, bytes: int, bloecke: list<string>} $inhalt
	 * @return string Prüfsumme, die die neue Tabelle haben muss
	 */
	private function fuellen(BlockQuelle $quelle, Verbindung $db, SchemaBau $bau, Tabelle $t, Tabelle $ziel, string $wo, array $inhalt, ?Umsetzung $umsetzung): string {
		$form = new Zeilenform($t);
		$zielT = self::umsortiert($t, $ziel);
		$zielForm = new Zeilenform($zielT);
		/** @var list<int> $stellen Spalten, in die geschrieben wird; erzeugte rechnet die Datenbank selbst */
		$stellen = [];
		foreach ($zielT->spalten as $i => $s) {
			if ($bau->ausdruck($s) === null) {
				$stellen[] = $i;
			}
		}
		$kopf = 'INSERT INTO ' . $wo . ' (' . implode(', ', array_map(static fn (int $i): string => $db->maskiert($zielT->spalten[$i]->name), $stellen)) . ') VALUES ';
		$je = max(1, min(self::JE_BEFEHL, intdiv(self::PLATZHALTER, max(1, count($stellen)))));
		$paket = $db->art === Verbindung::MYSQL ? (int)($db->wert('SELECT @@max_allowed_packet') ?? '0') : PHP_INT_MAX;
		$voll = null;
		$quellSumme = new Zeilensumme();
		$zielSumme = new Zeilensumme();
		$zeilen = 0;
		$bytes = 0;
		$stapel = [];
		$db->beginnen();
		foreach (BlockZeilen::lesen($quelle, 't', $inhalt['bloecke']) as $json) {
			[$werte, $alsBytes] = $form->lesen($json);
			$wert = $form->pruefwert($werte);
			$quellSumme->dazu($wert);
			if ($umsetzung !== null) {
				[$werte, $alsBytes] = $umsetzung->zeile($werte, $alsBytes);
				$wert = $zielForm->pruefwert($werte);
			}
			$zielSumme->dazu($wert);
			$zeilen++;
			$laenge = strlen($json);
			if ($laenge > $paket - 65536 && $laenge > 65536) {
				throw new DatenbankFehler(DatenbankFehler::ZEILE_ZU_GROSS, $t->name);
			}
			if ($bytes > 0 && $bytes + $laenge > min(self::BYTES_JE_BEFEHL, intdiv($paket, 2))) {
				$this->einfuegen($db, $kopf, $stapel, $stellen, $zielT, null);
				$stapel = [];
				$bytes = 0;
			}
			$stapel[] = [$werte, $alsBytes];
			$bytes += $laenge;
			if (count($stapel) === $je) {
				$voll ??= $db->vorbereiten($kopf . self::platzhalter($je, $stellen, $zielT, $db->art), $t->name);
				$this->einfuegen($db, $kopf, $stapel, $stellen, $zielT, $voll);
				$stapel = [];
				$bytes = 0;
			}
		}
		$this->einfuegen($db, $kopf, $stapel, $stellen, $zielT, null);
		if ($zeilen !== $inhalt['zeilen']) {
			throw new DatenbankFehler(DatenbankFehler::ZEILENZAHL, $t->name);
		}
		if ($quellSumme->hex() !== $inhalt['pruefsumme']) {
			throw new DatenbankFehler(DatenbankFehler::PRUEFSUMME, $t->name);
		}
		$db->festschreiben();
		return $zielSumme->hex();
	}

	/** @param list<int> $stellen */
	private static function platzhalter(int $zeilen, array $stellen, Tabelle $t, string $art): string {
		$eine = array_map(static fn (int $i): string => self::gleitgenau($t->spalten[$i], $art) ? 'ks_zahl(?)' : '?', $stellen);
		return implode(', ', array_fill(0, $zeilen, '(' . implode(', ', $eine) . ')'));
	}

	private static function gleitgenau(Spalte $s, string $art): bool {
		return $art === Verbindung::SQLITE && ($s->art === Spalte::GLEIT || $s->art === Spalte::DEZIMAL);
	}

	/**
	 * @param list<array{list<int|float|string|null>, array<int, bool>}> $stapel
	 * @param list<int> $stellen
	 */
	private function einfuegen(Verbindung $db, string $kopf, array $stapel, array $stellen, Tabelle $t, ?\PDOStatement $s): void {
		if ($stapel === []) {
			return;
		}
		$s ??= $db->vorbereiten($kopf . self::platzhalter(count($stapel), $stellen, $t, $db->art), $t->name);
		$pg = $db->art === Verbindung::PGSQL;
		$n = 1;
		try {
			foreach ($stapel as [$werte, $alsBytes]) {
				foreach ($stellen as $i) {
					$w = $werte[$i];
					if ($w === null) {
						$s->bindValue($n++, null, \PDO::PARAM_NULL);
					} elseif ($pg && $t->spalten[$i]->art === Spalte::WAHR) {
						$s->bindValue($n++, in_array($w, [0, '0', 'f', 'false', ''], true) ? 'f' : 't');
					} elseif (is_int($w) && self::gleitgenau($t->spalten[$i], $db->art)) {
						// PDO reicht Ganzzahlen an eigene Funktionen nur mit 32 Bit weiter
						$s->bindValue($n++, (string)$w, \PDO::PARAM_STR);
					} elseif (is_int($w)) {
						$s->bindValue($n++, $w, \PDO::PARAM_INT);
					} elseif (in_array($t->spalten[$i]->art, [Spalte::GLEIT, Spalte::DEZIMAL], true) && in_array($w, ['Infinity', '-Infinity', INF, -INF], true)) {
						$unendlich = in_array($w, ['Infinity', INF], true) ? INF : -INF;
						$s->bindValue($n++, self::gleitgenau($t->spalten[$i], $db->art) ? Verbindung::gleit($unendlich) : ($unendlich > 0 ? 'Infinity' : '-Infinity'), \PDO::PARAM_STR);
					} elseif (is_float($w) && self::gleitgenau($t->spalten[$i], $db->art)) {
						$s->bindValue($n++, Verbindung::gleit($w), \PDO::PARAM_STR);
					} else {
						$s->bindValue($n++, is_float($w) ? Dezimalzahl::kurz($w) : $w, isset($alsBytes[$i]) ? \PDO::PARAM_LOB : \PDO::PARAM_STR);
					}
				}
			}
			$s->execute();
			$s->closeCursor();
		} catch (\PDOException $e) {
			throw Verbindung::fehler($e, $t->name);
		}
	}

	private function zaehler(Verbindung $db, SchemaBau $bau, Tabelle $ziel, string $wo, string $name, int $naechster): void {
		$s = $ziel->zaehlspalte();
		if ($s === null) {
			return;
		}
		// In einem Dump aus mehreren Teilen kann der Zähler älter sein als die letzten Zeilen
		$hoechster = (int)($db->wert('SELECT max(' . $db->maskiert($s->name) . ') FROM ' . $wo, [], $ziel->name) ?? '0');
		$bau->zaehler($ziel, $wo, $name, max($naechster, $hoechster + 1, 1));
	}

	private function pruefen(Verbindung $db, Tabelle $t, Tabelle $ziel, string $wo, int $zeilen, string $summe): void {
		$zielT = self::umsortiert($t, $ziel);
		$form = new Zeilenform($zielT);
		$ist = new Zeilensumme();
		$n = 0;
		$db->beginnen();
		foreach ((new TabellenLeser($db, $zielT, $wo))->lesen() as [$roh, $alsText, $alsBytes]) {
			$ist->dazu($form->schreiben($roh, $alsText, $alsBytes)[1]);
			$n++;
		}
		$db->festschreiben();
		if ($n !== $zeilen) {
			throw new DatenbankFehler(DatenbankFehler::ZEILENZAHL, $t->name);
		}
		if ($ist->hex() !== $summe) {
			throw new DatenbankFehler(DatenbankFehler::PRUEFSUMME, $t->name);
		}
	}
}
