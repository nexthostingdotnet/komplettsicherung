<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;

/** Alles neben den Dateibäumen: Konfiguration, App-Liste und was außerhalb liegt und deshalb nicht gesichert wird. */
class Umgebung {
	public function __construct(
		private Nextcloudpfade $pfade,
		private IDBConnection $db,
		private IUserManager $nutzer,
		private IAppConfig $appConfig,
		private Luecken $luecken,
	) {
	}

	/**
	 * Externe Speicher und Nutzerordner außerhalb des Datenverzeichnisses als „nicht gesichert“ vermerken.
	 */
	public function fremdesVermerken(int $lauf): void {
		if ($this->db->tableExists('external_mounts')) {
			foreach (Zeile::alle($this->db->executeQuery('SELECT mount_id, mount_point FROM *PREFIX*external_mounts ORDER BY mount_id')) as $z) {
				$this->luecken->merken($lauf, Luecken::EXTERNER_SPEICHER, Zeile::int($z, 'mount_id') . ':' . Zeile::str($z, 'mount_point'));
			}
		}
		$daten = $this->pfade->datenverzeichnis();
		$this->nutzer->callForSeenUsers(function (IUser $u) use ($daten, $lauf): ?bool {
			$heim = $u->getHome();
			$echt = realpath($heim);
			// Ein Heimatordner, der über einen Verweis hinausführt, steht schon beim Verweis; hier geht es um eigene Pfade
			if ($echt !== false && !str_starts_with($echt . '/', $daten . '/')) {
				$this->luecken->merken($lauf, Luecken::NUTZER_AUSSERHALB, $heim);
			}
			return null;
		});
	}

	/**
	 * config/*.php als Blöcke der Art „k“.
	 *
	 * @return list<array{name: string, groesse: int, mtime: int, rechte: int, bloecke: list<string>}>
	 */
	public function konfiguration(int $lauf, BlockSenke $senke): array {
		$aus = [];
		foreach ($this->pfade->konfigurationsdateien() as $datei) {
			clearstatcache(true, $datei);
			$s = @stat($datei);
			$inhalt = @file_get_contents($datei);
			if ($s === false || $inhalt === false) {
				$this->luecken->merken($lauf, Luecken::KONFIGURATION_UNLESBAR, basename($datei));
				continue;
			}
			$bloecke = [];
			foreach ($inhalt === '' ? [] : str_split($inhalt, BlockSenke::HOECHSTENS) as $t) {
				$bloecke[] = $senke->ablegen('k', $t);
			}
			$aus[] = ['name' => basename($datei), 'groesse' => strlen($inhalt), 'mtime' => $s['mtime'], 'rechte' => $s['mode'] & 07777, 'bloecke' => $bloecke];
		}
		return $aus;
	}

	/** @return array<string, array{version: string, an: string}> App => Version und „enabled“-Wert (yes, no oder Gruppen) */
	public function apps(): array {
		$aus = [];
		/** @var mixed $version */
		foreach ($this->appConfig->getAppInstalledVersions() as $app => $version) {
			$aus[$app] = ['version' => is_string($version) ? $version : '', 'an' => $this->appConfig->getValueString($app, 'enabled', 'no')];
		}
		return $aus;
	}
}
