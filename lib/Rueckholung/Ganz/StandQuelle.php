<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/**
 * Stände und Verzeichnisse einer Sicherung, so schmal wie die Rückholung der ganzen Nextcloud sie braucht. Umgesetzt über
 * Ablage\Staende und Ablage\BaumLeser. Vor dem ersten Lesen muss das Verzeichnis der Blöcke auf diesem Server bekannt sein.
 */
interface StandQuelle {
	/**
	 * Alle Stände, neueste zuerst
	 *
	 * @psalm-api Oberfläche
	 * @return list<array<string, mixed>> mindestens 'id' und 'zeit'
	 */
	public function liste(): array;

	/**
	 * @return array<string, mixed> ganzer Stand
	 * @throws \Exception wenn er fehlt oder beschädigt ist
	 */
	public function lesen(string $id): array;

	/**
	 * Einträge eines Verzeichnisses: name, art ('datei'|'ordner'|'link'), groesse, mtime, rechte, bloecke, baum
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function eintraege(string $baumId): \Generator;
}
