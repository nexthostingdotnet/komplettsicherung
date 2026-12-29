<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockQuelle;

/** Ergebnis einer DatenbankSicherung, geprüft und mit dem Aufbau aller Tabellen */
final class Dump {
	private const TABELLEN_HOECHSTENS = 10000;

	/**
	 * @param Verbindung::* $art
	 * @param array<string, Tabelle> $tabellen Name ohne Präfix => Aufbau
	 * @param array<string, array{zeilen: int, pruefsumme: string, bytes: int, bloecke: list<string>}> $inhalte
	 */
	private function __construct(
		public readonly string $art,
		public readonly array $tabellen,
		public readonly array $inhalte,
	) {
	}

	/**
	 * @param array<array-key, mixed> $ergebnis Rückgabe von DatenbankSicherung::schritt()
	 * @throws DatenbankFehler
	 */
	public static function lesen(BlockQuelle $quelle, array $ergebnis): self {
		$art = Feld::text($ergebnis, 'db_art');
		if (Feld::zahl($ergebnis, 'format') !== DatenbankSicherung::FORMAT || !in_array($art, [Verbindung::MYSQL, Verbindung::PGSQL, Verbindung::SQLITE], true)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'format');
		}
		$inhalte = [];
		foreach (Feld::felder($ergebnis, 'tabellen', self::TABELLEN_HOECHSTENS) as $t) {
			$summe = Feld::text($t, 'pruefsumme');
			if (preg_match('/^[0-9a-f]{32}$/D', $summe) !== 1) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, 'pruefsumme');
			}
			$inhalte[Name::pruefen(Feld::text($t, 'name'))] = ['zeilen' => max(0, Feld::zahl($t, 'zeilen')), 'pruefsumme' => $summe,
				'bytes' => max(0, Feld::zahl($t, 'bytes')), 'bloecke' => Feld::bloecke($t, 'bloecke')];
		}
		$tabellen = [];
		$klein = [];
		foreach (BlockZeilen::lesen($quelle, 's', Feld::bloecke($ergebnis, 'schema')) as $zeile) {
			$t = Tabelle::ausArray(Feld::json($zeile));
			if (isset($klein[strtolower($t->name)]) || !isset($inhalte[$t->name])) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, $t->name);
			}
			$klein[strtolower($t->name)] = true;
			$tabellen[$t->name] = $t;
		}
		if (count($tabellen) !== count($inhalte) || $tabellen === []) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'tabellen');
		}
		return new self($art, $tabellen, $inhalte);
	}

	public function bytes(): int {
		return array_sum(array_column($this->inhalte, 'bytes'));
	}

	public function zeilen(): int {
		return array_sum(array_column($this->inhalte, 'zeilen'));
	}
}
