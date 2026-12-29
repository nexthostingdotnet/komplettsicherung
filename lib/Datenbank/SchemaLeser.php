<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Liest den Aufbau aller Tabellen dieser Nextcloud (gleiches Präfix, auch die fremder Apps) aus der Datenbank. */
abstract class SchemaLeser {
	/** @var list<array{art: string, tabelle: string}> */
	protected array $hinweise = [];
	/** Alle Tabellen kennen Transaktionen, ein Dump am Stück ist also in sich stimmig */
	protected bool $transaktional = true;

	public function __construct(
		protected Verbindung $db,
	) {
	}

	public static function fuer(Verbindung $db): self {
		return match ($db->art) {
			Verbindung::MYSQL => new SchemaLeserMysql($db),
			Verbindung::PGSQL => new SchemaLeserPgsql($db),
			Verbindung::SQLITE => new SchemaLeserSqlite($db),
		};
	}

	/** @return list<Tabelle> sortiert nach Name */
	public function lesen(): array {
		$this->hinweise = [];
		$this->transaktional = true;
		$aus = $this->tabellen();
		usort($aus, static fn (Tabelle $a, Tabelle $b): int => strcmp($a->name, $b->name));
		return $aus;
	}

	/** @return list<Tabelle> */
	abstract protected function tabellen(): array;

	/** @return list<array{art: string, tabelle: string}> Was nicht mitkommt, zum Beispiel Ansichten und Auslöser */
	public function hinweise(): array {
		return $this->hinweise;
	}

	public function transaktional(): bool {
		return $this->transaktional;
	}

	protected function hinweis(string $art, string $tabelle): void {
		$h = ['art' => $art, 'tabelle' => $tabelle];
		if (!in_array($h, $this->hinweise, true)) {
			$this->hinweise[] = $h;
		}
	}

	/** Tabellenname ohne Präfix, null = gehört nicht zu dieser Nextcloud */
	protected function kurz(string $name): ?string {
		$p = $this->db->praefix;
		if (($p !== '' && !str_starts_with($name, $p)) || strlen($name) === strlen($p) || Name::istHilfstabelle($name)) {
			return null;
		}
		return substr($name, strlen($p));
	}

	/**
	 * Zeilen nach Tabelle gruppieren; fremde Tabellen fallen weg
	 *
	 * @param list<array<string, mixed>> $zeilen
	 * @return array<string, list<array<string, mixed>>>
	 */
	protected function jeTabelle(array $zeilen): array {
		$aus = [];
		foreach ($zeilen as $z) {
			$t = $this->kurz(Feld::text($z, 'tabelle'));
			if ($t !== null) {
				$aus[$t][] = $z;
			}
		}
		return $aus;
	}

	/**
	 * Indexe aus Zeilen „eine je Indexspalte“ zusammensetzen. Indexe über Ausdrücke kommen nicht mit.
	 *
	 * @param list<array<string, mixed>> $zeilen mit name, spalte, laenge, absteigend, klasse, eindeutig, primaer, verfahren, bedingung
	 * @return list<Index>
	 */
	protected function indexe(string $tabelle, array $zeilen): array {
		$gruppen = [];
		foreach ($zeilen as $z) {
			$gruppen[Feld::text($z, 'name')][] = $z;
		}
		$aus = [];
		foreach ($gruppen as $name => $teile) {
			$spalten = [];
			foreach ($teile as $z) {
				if (!isset($z['spalte'])) {
					$this->hinweis('index_ausgelassen', $tabelle);
					continue 2;
				}
				$spalten[] = [
					'name' => Feld::text($z, 'spalte'),
					'laenge' => Feld::zahlOderNull($z, 'laenge') ?? 0,
					'absteigend' => Feld::wahr($z, 'absteigend'),
					'klasse' => Feld::textOderNull($z, 'klasse') ?? '',
				];
			}
			$z = $teile[0];
			$bedingung = Feld::textOderNull($z, 'bedingung') ?? '';
			if ($bedingung !== '' && !Ausdruck::erlaubt($bedingung)) {
				$this->hinweis('index_ausgelassen', $tabelle);
				continue;
			}
			$verfahren = strtolower(Feld::textOderNull($z, 'verfahren') ?? '');
			try {
				/** @psalm-suppress RedundantCast ein Name nur aus Ziffern wird als Feldschlüssel zur Zahl */
				$aus[] = new Index((string)$name, $spalten, Feld::wahr($z, 'eindeutig'), Feld::wahr($z, 'primaer'),
					$verfahren === 'btree' ? '' : $verfahren, $bedingung);
			} catch (DatenbankFehler) {
				$this->hinweis('index_ausgelassen', $tabelle);
			}
		}
		usort($aus, static fn (Index $a, Index $b): int => [$b->primaer, $a->name] <=> [$a->primaer, $b->name]);
		return $aus;
	}

	/**
	 * Fremdschlüssel aus Zeilen „eine je Spalte“; Ziele außerhalb dieser Nextcloud kommen nicht mit
	 *
	 * @param list<array<string, mixed>> $zeilen mit name, spalte, ziel, zielspalte, loeschen, aendern
	 * @return list<Fremdschluessel>
	 */
	protected function fremdschluessel(string $tabelle, array $zeilen): array {
		$gruppen = [];
		foreach ($zeilen as $z) {
			$gruppen[Feld::text($z, 'name')][] = $z;
		}
		$aus = [];
		foreach ($gruppen as $name => $teile) {
			$ziel = $this->kurz(Feld::text($teile[0], 'ziel'));
			if ($ziel === null) {
				$this->hinweis('fremdschluessel_ausgelassen', $tabelle);
				continue;
			}
			/** @psalm-suppress RedundantCast wie bei den Indexen */
			$aus[] = new Fremdschluessel((string)$name, array_map(static fn (array $z): string => Feld::text($z, 'spalte'), $teile), $ziel,
				array_map(static fn (array $z): string => Feld::text($z, 'zielspalte'), $teile),
				Feld::text($teile[0], 'loeschen'), Feld::text($teile[0], 'aendern'));
		}
		usort($aus, static fn (Fremdschluessel $a, Fremdschluessel $b): int => strcmp($a->name, $b->name));
		return $aus;
	}

	/** Text in SQL-Schreibweise 'a''b' zurück in den Text, null = kein einfacher Text */
	protected static function ausLiteral(string $sql): ?string {
		return preg_match("/^'((?:[^']|'')*)'$/Ds", $sql, $t) === 1 ? str_replace("''", "'", $t[1]) : null;
	}
}
