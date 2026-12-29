<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Ein Index oder Primärschlüssel im neutralen Schema */
final class Index {
	/**
	 * @param list<array{name: string, laenge: int, absteigend: bool, klasse: string}> $spalten laenge: nur die ersten n
	 *                                                                                          Zeichen (MySQL), klasse: Operatorklasse (PostgreSQL)
	 * @param string $verfahren btree, hash, gin, gist, brin, fulltext, spatial; '' = üblich
	 * @param string $bedingung Teilindex: WHERE-Ausdruck
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $spalten,
		public readonly bool $eindeutig,
		public readonly bool $primaer = false,
		public readonly string $verfahren = '',
		public readonly string $bedingung = '',
	) {
		if ($spalten === [] || !in_array($verfahren, ['', 'btree', 'hash', 'gin', 'gist', 'brin', 'fulltext', 'spatial'], true)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'index');
		}
		foreach ([$name, ...array_column($spalten, 'name')] as $n) {
			Name::pruefen($n);
		}
		foreach ($spalten as $s) {
			if ($s['klasse'] !== '' && preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $s['klasse']) !== 1) {
				throw new DatenbankFehler(DatenbankFehler::NAME, 'index');
			}
		}
	}

	/** @return list<string> */
	public function namen(): array {
		return array_column($this->spalten, 'name');
	}

	/** @return array<string, mixed> */
	public function alsArray(): array {
		return array_filter([
			'name' => $this->name,
			'spalten' => array_map(static fn (array $s): array => array_filter($s), $this->spalten),
			'eindeutig' => $this->eindeutig,
			'primaer' => $this->primaer,
			'verfahren' => $this->verfahren,
			'bedingung' => $this->bedingung,
		]);
	}

	/** @param array<array-key, mixed> $a */
	public static function ausArray(array $a): self {
		$spalten = [];
		foreach (Feld::felder($a, 'spalten', 64) as $s) {
			$spalten[] = [
				'name' => Feld::text($s, 'name'),
				'laenge' => max(0, Feld::zahlOderNull($s, 'laenge') ?? 0),
				'absteigend' => Feld::wahr($s, 'absteigend'),
				'klasse' => Feld::textOderNull($s, 'klasse') ?? '',
			];
		}
		return new self(Feld::text($a, 'name'), $spalten, Feld::wahr($a, 'eindeutig'), Feld::wahr($a, 'primaer'),
			Feld::textOderNull($a, 'verfahren') ?? '', Feld::textOderNull($a, 'bedingung') ?? '');
	}
}
