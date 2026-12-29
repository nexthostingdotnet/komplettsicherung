<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Quelle;

use OCA\Komplettsicherung\Quelle\Ausschluss;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AusschlussTest extends TestCase {
	/** @return list<array{string, bool, ?string}> */
	public static function faelle(): array {
		return [
			['appdata_oc1/preview', true, 'vorschau'],
			['appdata_oc1/js', true, 'zwischenspeicher'],
			['appdata_oc1/komplettsicherung', true, 'arbeitsordner'],
			['appdata_oc1/theming', true, null],
			['appdata_oc1/mail/preview', true, null],
			['alice/uploads', true, 'uploads'],
			['alice/cache', true, 'zwischenspeicher'],
			['anna.log/uploads', true, 'uploads'],
			['alice/files_versions', true, null],
			['alice/files_trashbin', true, null],
			['alice/files/uploads', true, null],
			['alice/files/cache', true, null],
			['alice/files/preview', true, null],
			['alice/files/film.part', false, 'teiluebertragung'],
			['updater-oc1', true, 'updater'],
			['komplettsicherung-vorher-20261223-010203-0a1b2c3d', true, 'vorher'],
			['komplettsicherung-neu-20261223-010203-0a1b2c3d', true, 'vorher'],
			['komplettsicherung-rueckholung', true, 'vorher'],
			['owncloud.db.ksvorher-0a1b2c3d', false, 'datenbankdatei'],
			['owncloud.db.ksneu-0a1b2c3d-wal', false, 'datenbankdatei'],
			['komplettsicherung-abbild-0a1b2c3d4e5f.db-journal', false, 'datenbankdatei'],
			['nextcloud.log', false, 'log'],
			['nextcloud.log.1', false, 'log'],
			// Heimatordner: Benutzernamen dürfen Punkte und Bindestriche enthalten
			['komplettsicherung-notizen', true, null],
			['komplettsicherung-test', true, null],
			['komplettsicherung-vorher-x', true, null],
			['komplettsicherung-vorher-20261223-010203-0a1b2c3d-anna', true, null],
			['updater-anna', true, null],
			['updater-oc1-anna', true, null],
			['anna.log', true, null],
			['team.log.1', true, null],
			['owncloud.db', true, null],
			['owncloud.db.kstest', false, null],
			['alice/files/server.log', false, null],
			['alice/files/audit.txt', false, 'log'],
			['owncloud.db', false, 'datenbankdatei'],
			['owncloud.db-wal', false, 'datenbankdatei'],
			['alice/files/owncloud.db', false, null],
			['.ncdata', false, null],
			['__groupfolders/1', true, null],
		];
	}

	#[DataProvider('faelle')]
	public function testRegel(string $pfad, bool $ordner, ?string $regel): void {
		$a = new Ausschluss('/daten', 'oc1', 'owncloud.db', ['/daten/alice/files/audit.txt']);
		self::assertSame($regel, $a->regel('daten', $pfad, $ordner));
		self::assertNull($a->regel('apps/0', $pfad, $ordner));
	}

	/** Daten auf einer eigenen Festplatte: Sonst wäre jede Sicherung „nicht vollständig“ */
	public function testFundbueroDerFestplatte(): void {
		$a = new Ausschluss('/daten', 'oc1', null, []);
		self::assertSame('fundbuero', $a->regel('daten', 'lost+found', true));
		self::assertSame('fundbuero', $a->regel('apps/0', 'lost+found', true));
		self::assertNull($a->regel('daten', 'lost+found', false));
		self::assertNull($a->regel('daten', 'alice/files/lost+found', true));
	}

	public function testKopienDerRueckholungNebenApps(): void {
		$a = new Ausschluss('/daten', 'oc1', null, []);
		self::assertSame('vorher', $a->regel('apps/0', '.komplettsicherung-vorher-20261223-010203-0a1b2c3d', true));
		self::assertSame('vorher', $a->regel('themes', '.komplettsicherung-neu-20261223-010203-0a1b2c3d', true));
		self::assertNull($a->regel('themes', '.komplettsicherung-neu-1', true));
		self::assertNull($a->regel('apps/0', 'komplettsicherung', true));
		self::assertNull($a->regel('apps/0', 'mail/.komplettsicherung-neu-20261223-010203-0a1b2c3d', true));
	}
}
