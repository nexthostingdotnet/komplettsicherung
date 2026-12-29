<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\IL10N;

/**
 * Verständliche Texte zu Fehlercodes, Schritten und Hinweisen, für occ und die Verwaltungsseite
 *
 * @psalm-import-type Hinweis from GanzRueckholung
 */
final class GanzText {
	/** Was eine Datenbank nicht wieder anlegen konnte. Begriffe aus SQL, in jeder Sprache gleich */
	private const DATENBANKTEIL = [
		'index_ausgelassen' => 'INDEX',
		'zaehler_ausgelassen' => 'AUTOINCREMENT',
		'fremdschluessel_ausgelassen' => 'FOREIGN KEY',
		'ausloeser_ausgelassen' => 'TRIGGER',
		'ansicht_ausgelassen' => 'VIEW',
		'pruefbedingung_ausgelassen' => 'CHECK',
		'erzeugte_spalte_als_werte' => 'GENERATED COLUMN',
	];

	public static function fehler(IL10N $l, string $code, string $stelle = ''): string {
		return match ($code) {
			GanzFehler::LAEUFT => $l->t('A restore is already running.'),
			GanzFehler::OFFEN => $l->t('An earlier restore was interrupted. Continue it or undo it first.'),
			GanzFehler::KEINE_OFFEN => $l->t('There is no restore to continue or undo.'),
			GanzFehler::SICHERUNG_LAEUFT => $l->t('A backup or another task of this app is still running. Wait until it is finished or cancel it, then try again.'),
			GanzFehler::UMGESCHALTET => $l->t('The safety copy of the last restore still exists. Undo that restore or delete its safety copy first.'),
			GanzFehler::NICHT_VERBUNDEN => $l->t('No backup storage is connected.'),
			GanzFehler::KEIN_STAND => $l->t('There is no backup with this ID in the storage.'),
			GanzFehler::STAND => $l->t('This backup cannot be used for a full restore because its contents are not as expected.'),
			GanzFehler::OHNE_DATENBANK => $l->t('This backup does not contain the database.'),
			GanzFehler::SCHADEN => $l->t('Data of this backup is missing or damaged in the storage. Nothing was changed. Choose another backup, or confirm that you want to restore this one anyway.'),
			GanzFehler::SERVER_AELTER => $l->t('This server runs an older Nextcloud than the backup (%1$s). Install at least that version first.', [$stelle]),
			GanzFehler::SERVER_ZU_NEU => $l->t('This server is more than one major version newer than the backup (%1$s). Install a closer version, restore, then update.', [$stelle]),
			GanzFehler::APP_AELTER => $l->t('The backup was made with a newer version of this app (%1$s). Update the app first.', [$stelle]),
			GanzFehler::PLATZ => $l->t('There is not enough free space. The current data stays next to the restored data until you delete it.'),
			GanzFehler::KONFIG_SCHREIBEN => $l->t('The file config.php cannot be written.'),
			GanzFehler::KONFIG_INHALT => $l->t('The settings in the backup cannot be read.'),
			GanzFehler::KONFIG_FEST => $l->t('The setting "%1$s" is fixed on this server by another file or an environment variable and differs from the backup.', [$stelle]),
			GanzFehler::DATENORDNER => $l->t('The data directory is missing or cannot be written.'),
			GanzFehler::EINGEHAENGT => $l->t('A folder inside the data directory or the apps directory is a separate mount and cannot be swapped.'),
			GanzFehler::DATEI => $l->t('A file or folder could not be written.'),
			GanzFehler::NAME => $l->t('The backup contains an invalid file name.'),
			GanzFehler::PROTOKOLL => $l->t('The log of the restore cannot be read or written.'),
			GanzFehler::NUR_CRON => $l->t('A full restore needs the background job mode "Cron" or the command line.'),
			DatenbankFehler::ART => $l->t('This type of database is not supported.'),
			DatenbankFehler::OBJEKTSPEICHER => $l->t('Object storage as primary storage is not supported.'),
			DatenbankFehler::TYP => $l->t('The database types differ, and "%1$s" cannot be transferred. Use the same type of database as in the backup.', [$stelle]),
			DatenbankFehler::RECHTE => $l->t('The database user is missing permissions to create tables or schemas.'),
			DatenbankFehler::ZEILE_ZU_GROSS => $l->t('A database row is larger than this database server accepts. Raise max_allowed_packet.'),
			DatenbankFehler::ZEILENZAHL, DatenbankFehler::PRUEFSUMME => $l->t('The restored table "%1$s" does not match the backup.', [$stelle]),
			DatenbankFehler::INHALT, DatenbankFehler::NAME => $l->t('The database in the backup is damaged or invalid.'),
			DatenbankFehler::BENUTZT => $l->t('The database is in use by another process. Try again in a moment.'),
			ZielFehler::DROSSELUNG => $l->t('The storage is currently refusing further requests. Try again later.'),
			default => self::ausSpeicher($l, $code) ?? $l->t('The restore failed. Details are in the Nextcloud log.'),
		};
	}

	/** Was Speicher und Ablage melden, sagt Fehlertext; null = auch dort unbekannt */
	private static function ausSpeicher(IL10N $l, string $code): ?string {
		$text = Fehlertext::text($l, $code);
		return $text === Fehlertext::text($l, '') ? null : $text;
	}

	/** @param Hinweis $h */
	public static function hinweis(IL10N $l, array $h): string {
		return $h['art'] === GanzRueckholung::ANGEPASST
			? $l->n('Table "%1$s", column "%2$s": this type of database cannot store %n value exactly. The closest possible value was used.', 'Table "%1$s", column "%2$s": this type of database cannot store %n values exactly. The closest possible values were used.', $h['anzahl'] ?? 0, [$h['tabelle'], $h['spalte'] ?? ''])
			: $l->t('Table "%1$s": an index or counter could not be recreated (%2$s).', [$h['tabelle'], self::DATENBANKTEIL[$h['art']] ?? 'SQL']);
	}

	/** Nach einer Rückholung der ganzen Nextcloud: Wie geht es mit den Sicherungen weiter? */
	public static function danach(IL10N $l, bool $besitz): string {
		return $besitz ? $l->t('Backups continue in the same storage folder. The next one reads all files again and takes longer.') : self::neuerServer($l);
	}

	public static function neuerServer(IL10N $l): string {
		return $l->t('This Nextcloud now counts as a new server and makes no backups yet. If it should continue the backups in the same storage folder, take over the folder on the settings page or with "occ komplettsicherung:uebernehmen".');
	}

	/** Alter eines Stands, neben dem Datum */
	public static function alter(IL10N $l, int $sekunden): string {
		return match (true) {
			$sekunden < 3600 => $l->t('less than an hour ago'),
			$sekunden < 2 * 86400 => $l->n('%n hour ago', '%n hours ago', intdiv($sekunden, 3600)),
			default => $l->n('%n day ago', '%n days ago', intdiv($sekunden, 86400)),
		};
	}

	/** Warnung, wenn der neueste Stand älter ist, als es bei täglicher Sicherung sein kann; sonst null */
	public static function veraltet(IL10N $l, int $alter): ?string {
		return $alter < 2 * 86400 ? null : $l->t('The newest backup is older than two days. If newer ones should exist, check first who has access to the storage: whoever controls it can remove backups without a trace.');
	}

	/** Was mit Sitzungen und App-Passwörtern geschieht */
	public static function sitzungen(IL10N $l, bool $abmelden): string {
		return $abmelden
			? $l->t('All sessions and app passwords are removed. Everyone has to sign in again on all devices.')
			: $l->t('Sessions and app passwords from the backup are valid again, including those revoked since then.');
	}

	/** Name eines Schritts, null = nicht eigens nennen */
	public static function schritt(IL10N $l, string $schritt): ?string {
		return match (true) {
			$schritt === 'pruefen' => $l->t('Checking requirements'),
			$schritt === 'schaden' => $l->t('Data in the storage is damaged. Checking whether this backup is affected'),
			$schritt === 'warten' => $l->t('Waiting for a running backup to finish'),
			$schritt === 'wartung' => $l->t('Turning on maintenance mode'),
			$schritt === 'dateien' => $l->t('Fetching files'),
			$schritt === 'apps' => $l->t('Fetching apps'),
			$schritt === 'themes' => $l->t('Fetching themes'),
			$schritt === 'datenbank' => $l->t('Loading and verifying the database'),
			$schritt === 'konfiguration' => $l->t('Merging settings'),
			$schritt === 'tausch_ordner_0' => $l->t('Swapping files'),
			$schritt === 'tausch_datenbank' => $l->t('Swapping the database'),
			$schritt === 'zurueck_datenbank' => $l->t('Bringing back the previous database'),
			$schritt === 'zurueck_ordner_0' => $l->t('Bringing back the previous files'),
			default => null,
		};
	}
}
