<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

/** Nimmt die Aufrufe der Migration entgegen und macht SQLite-Befehle daraus. */
final class Tabelle {
	/** @var array<string, string> */
	private array $spalten = [];
	/** @var list<string> */
	private array $nachher = [];

	public function __construct(
		private string $name,
	) {
	}

	public function addColumn(string $n, string $art, array $o = []): void {
		$this->spalten[$n] = $n . match (true) {
			isset($o['autoincrement']) => ' INTEGER PRIMARY KEY AUTOINCREMENT',
			in_array($art, ['string', 'text'], true) => ' TEXT',
			default => ' INTEGER',
		} . (($o['notnull'] ?? false) && !isset($o['autoincrement']) ? ' NOT NULL' : '') . (array_key_exists('default', $o) ? ' DEFAULT ' . (is_int($o['default']) ? $o['default'] : "'" . $o['default'] . "'") : '');
	}

	/** @param list<string> $s */
	public function setPrimaryKey(array $s): void {
		if (!str_contains($this->spalten[$s[0]], 'PRIMARY')) {
			$this->nachher[] = 'CREATE UNIQUE INDEX ' . $this->name . '_pk ON ' . $this->name . ' (' . implode(',', $s) . ')';
		}
	}

	/** @param list<string> $s */
	public function addIndex(array $s, string $n): void {
		$this->nachher[] = 'CREATE INDEX ' . $n . ' ON ' . $this->name . ' (' . implode(',', $s) . ')';
	}

	/** @param list<string> $s */
	public function addUniqueIndex(array $s, string $n): void {
		$this->nachher[] = 'CREATE UNIQUE INDEX ' . $n . ' ON ' . $this->name . ' (' . implode(',', $s) . ')';
	}

	/** @return list<string> */
	public function sql(): array {
		return ['CREATE TABLE ' . $this->name . ' (' . implode(', ', $this->spalten) . ')', ...$this->nachher];
	}
}
