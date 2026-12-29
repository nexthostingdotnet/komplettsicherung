<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Notification;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Sicherungslauf;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\IL10N;

/** Fehlercode => Satz für Menschen: was los ist und was zu tun ist. */
final class Fehlertext {
	/** Für die Seite mit dem Notfallschlüssel, neben „Neuen Schlüssel erzeugen“ */
	public static function schluesselAbgeflossen(IL10N $l): string {
		return $l->t('A new recovery key does not help if someone else already has the old one: the backup keeps its main key, and anyone who has opened it once can still read it. In that case set up a new, empty storage folder, make a new backup there and delete the old one.');
	}

	/** Wie ein Server zum Besitzer wird; hinter die Meldung, dass er es nicht ist */
	public static function uebernehmen(IL10N $l): string {
		return $l->t('If this server should make the backups, take over the storage folder on the settings page or with "occ komplettsicherung:uebernehmen".');
	}

	/** Dasselbe, wenn dieser Server seinen Zugang zum Speicher verloren hat */
	public static function neuVerbinden(IL10N $l): string {
		return $l->t('If this server should make the backups, connect it to the storage again on the settings page and take over the storage folder there.');
	}

	/** @param string $name Server, der die Ablage führt; leer = unbekannt */
	public static function andererServer(IL10N $l, string $name): string {
		return $name === '' ? self::text($l, AblageFehler::ANDERER_SERVER) : $l->t('The server %1$s makes the backups in this storage folder.', [$name]);
	}

	/** @param string $name Server, der die Ablage bisher geführt hat; leer = unbekannt */
	public static function bisherAnderer(IL10N $l, string $name): string {
		return $name === '' ? $l->t('Another server has made the backups in this storage folder so far.') : $l->t('The server %1$s has made the backups in this storage folder so far.', [$name]);
	}

	/** Was dieser Server darf, solange ein anderer die Ablage führt */
	public static function nurLesen(IL10N $l): string {
		return $l->t('This Nextcloud is not being backed up. You can still open all backups and restore from them.');
	}

	/** Vor dem Übernehmen, als Frage an den Admin */
	public static function uebernahmeFolgen(IL10N $l, string $name): string {
		return self::bisherAnderer($l, $name) . ' ' . $l->t('If you take over, only this server makes backups there, and the other one stops. This server then also removes old backups of the other one, according to its own rules. If both should keep making backups, give each of them its own storage folder.');
	}

	/** Was beim Zurückholen einzelner Dateien nicht ging und was hilft, in denselben Sätzen wie saetze() in src/hinweise.ts */
	public static function holhinweis(IL10N $l, string $code, int $zahl): string {
		[$satz, $rat] = match ($code) {
			'holen_daten_beschaedigt' => [$l->n('{count} file is damaged in the backup and was not restored.', '{count} files are damaged in the backup and were not restored.', $zahl), $l->t('Try an older backup.')],
			'holen_nicht_geschrieben' => [$l->n('{count} file could not be written.', '{count} files could not be written.', $zahl), $l->t('Check the free space and the quota of the account.')],
			'holen_kein_platz' => [$l->n('{count} file was not replaced because the server does not have enough free space. The existing file was left as it is.', '{count} files were not replaced because the server does not have enough free space. The existing files were left as they are.', $zahl), $l->t('Free up space on the server, then restore them again.')],
			'holen_name_nicht_erlaubt' => [$l->n('{count} name is not allowed here. The file was given a similar name.', '{count} names are not allowed here. The files were given similar names.', $zahl), ''],
			'holen_anderes_vorhanden' => [$l->n('In {count} place there is now something else with the same name. It was left as it is.', 'In {count} places there is now something else with the same name. It was left as it is.', $zahl), $l->t('Restore these files into a new folder.')],
			'holen_fremder_speicher' => [$l->n('{count} file belongs to a shared folder or external storage and was not overwritten.', '{count} files belong to a shared folder or external storage and were not overwritten.', $zahl), $l->t('Restore these files into a new folder.')],
			'holen_verweis' => [$l->n('{count} symbolic link was skipped.', '{count} symbolic links were skipped.', $zahl), ''],
			default => [$l->t('Not restored (%1$s): %2$s', [$code, (string)$zahl]), ''],
		};
		return trim(str_replace('{count}', (string)$zahl, $satz) . ' ' . $rat);
	}

	public static function text(IL10N $l, string $code): string {
		return match ($code) {
			LaufFehler::BELEGT => $l->t('Another backup or restore is already running.'),
			LaufFehler::VERMIETUNG_VERLOREN => $l->t('Another process has taken over this task.'),
			LaufFehler::NICHT_EINGERICHTET => $l->t('No storage is set up yet.'),
			LaufFehler::NICHT_BESTAETIGT => $l->t('The recovery key has not been confirmed yet. The first backup starts after that.'),
			LaufFehler::OBJEKTSPEICHER, DatenbankFehler::OBJEKTSPEICHER => $l->t('This Nextcloud keeps its files in object storage as primary storage. This version cannot back that up.'),
			LaufFehler::ORACLE => $l->t('Oracle databases are not supported.'),
			DatenbankFehler::ART => $l->t('This type of database is not supported.'),
			DatenbankFehler::RECHTE => $l->t('The database user is missing permissions that the backup needs.'),
			DatenbankFehler::SCHEMA_WECHSELT => $l->t('The database was changed by an update during the backup. The backup tries again.'),
			DatenbankFehler::ABFRAGE, DatenbankFehler::BENUTZT => $l->t('The database could not be read. Details are in the Nextcloud log.'),
			LaufFehler::DATENVERZEICHNIS => $l->t('The data directory is missing or empty. Is the disk mounted?'),
			LaufFehler::ARBEITSORDNER => $l->t('There is not enough free space in the data directory, or it is not writable.'),
			LaufFehler::VERSCHLUESSELUNG => $l->t('Single files cannot be restored while server-side encryption is enabled.'),
			LaufFehler::ABGEBROCHEN => $l->t('Cancelled.'),
			LaufFehler::ABSTUERZE => $l->t('The task was terminated several times without making progress. Check the memory and time limits of PHP.'),
			LaufFehler::LUECKENHAFT => $l->t('Parts of the new backup are missing in the storage. Check the storage.'),
			LaufFehler::KEIN_STAND => $l->t('There is no backup with this ID in the storage.'),
			LaufFehler::VERZEICHNIS => $l->t('The list of the backed up data is still being loaded from the storage. Try again in a moment.'),
			AblageFehler::BLOCK_FEHLT => $l->t('Data is missing in the storage.'),
			AblageFehler::BESCHAEDIGT => $l->t('Data in the storage is damaged or has been changed.'),
			AblageFehler::SCHLUESSEL => $l->t('The key does not match this backup.'),
			AblageFehler::FORMAT => $l->t('The backup was made by a newer version of this app.'),
			AblageFehler::BELEGT => $l->t('Another Nextcloud uses this storage folder.'),
			AblageFehler::ANDERER_SERVER => $l->t('The backups in this storage folder are made by another Nextcloud, so this server makes none.'),
			AblageFehler::BESITZER_GEAENDERT => $l->t('In the meantime, another server has started to make the backups in this storage folder. Nothing was changed. Check which server it is now and confirm again.'),
			ZielFehler::VERBINDUNG => $l->t('The storage cannot be reached.'),
			ZielFehler::ANMELDUNG => $l->t('The storage rejects the credentials.'),
			ZielFehler::RECHTE => $l->t('The credentials are correct but do not allow this action.'),
			ZielFehler::VOLL => $l->t('The storage is full.'),
			ZielFehler::GESPERRT => $l->t('The provider has locked the storage.'),
			ZielFehler::FEHLT => $l->t('The storage folder does not exist.'),
			ZielFehler::DROSSELUNG => $l->t('The storage limits the number of requests. The backup will be continued later.'),
			ZielFehler::SERVER => $l->t('The storage reports an internal error.'),
			ZielFehler::EINSTELLUNG => $l->t('The storage settings are incomplete or wrong.'),
			Sicherungslauf::AUFGESCHOBEN => $l->t('The storage does not allow deleting at the moment, for example because its trash is full. The backup is complete. Old backups will be removed later.'),
			Sicherungslauf::SPERRE_ALT => $l->t('The lock file in the storage could not be replaced. It expires by itself and does not stop the next backup.'),
			Sicherungslauf::KOPF_ALT => $l->t('The key file in the storage is damaged and could not be replaced yet. The next backup tries again. Until then the backup can only be opened from this server.'),
			default => $l->t('An unexpected error occurred. Details are in the Nextcloud log.'),
		};
	}
}
