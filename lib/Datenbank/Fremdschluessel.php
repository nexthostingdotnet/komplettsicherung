<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Ein Fremdschlüssel zwischen zwei Tabellen dieser Nextcloud (Tabellennamen ohne Präfix) */
final class Fremdschluessel {
	private const AKTIONEN = ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'];

	/**
	 * @param list<string> $spalten
	 * @param list<string> $zielspalten
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $spalten,
		public readonly string $ziel,
		public readonly array $zielspalten,
		public readonly string $beiLoeschen,
		public readonly string $beiAendern,
	) {
		foreach ([$name, $ziel, ...$spalten, ...$zielspalten] as $n) {
			Name::pruefen($n);
		}
		if ($spalten === [] || count($spalten) !== count($zielspalten)
			|| !in_array($beiLoeschen, self::AKTIONEN, true) || !in_array($beiAendern, self::AKTIONEN, true)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'fremdschluessel');
		}
	}

	/** @return array<string, mixed> */
	public function alsArray(): array {
		return ['name' => $this->name, 'spalten' => $this->spalten, 'ziel' => $this->ziel, 'zielspalten' => $this->zielspalten,
			'bei_loeschen' => $this->beiLoeschen, 'bei_aendern' => $this->beiAendern];
	}

	/** @param array<array-key, mixed> $a */
	public static function ausArray(array $a): self {
		return new self(Feld::text($a, 'name'), Feld::texte($a, 'spalten'), Feld::text($a, 'ziel'), Feld::texte($a, 'zielspalten'),
			Feld::text($a, 'bei_loeschen'), Feld::text($a, 'bei_aendern'));
	}
}
