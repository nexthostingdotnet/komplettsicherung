// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Sätze zu den Codes, die mit einer Zahl kommen und deshalb im Browser stehen (lib/Lauf/Luecken.php, Rueckhollauf.php).
import type { Hinweis, Lage, Lauf, Stand } from './typen.ts'
import { zahl } from './format.ts'
import { n, t } from './l10n.ts'
import { letzteSicherung } from './logik.ts'

/** Diese Codes bedeuten: Es fehlt etwas, das hineingehört. */
const FEHLT = ['ordner_unlesbar', 'datei_unlesbar', 'datei_zu_gross', 'konfiguration_unlesbar', 'datenbank_fehlt', 'nutzer_ausserhalb',
	'holen_nicht_im_stand', 'holen_daten_beschaedigt', 'holen_nicht_geschrieben', 'holen_kein_platz']

export interface Hinweistext {
	code: string
	text: string
	/** was zu tun ist, leer = nichts */
	rat: string
	fehlt: boolean
	beispiele: string[]
}

export function hinweis(h: Hinweis): Hinweistext {
	const [text, rat] = saetze(h.code, h.zahl)
	return { code: h.code, text, rat, fehlt: FEHLT.includes(h.code), beispiele: h.beispiele }
}

function saetze(code: string, z: number): [string, string] {
	const w = { count: zahl(z) }
	switch (code) {
	case 'ordner_unlesbar': return [n('komplettsicherung', '{count} folder could not be read and is missing.', '{count} folders could not be read and are missing.', z, w), rechte()]
	case 'datei_unlesbar': return [n('komplettsicherung', '{count} file could not be read and is missing.', '{count} files could not be read and are missing.', z, w), rechte()]
	case 'datei_zu_gross': return [n('komplettsicherung', '{count} file is too large to be backed up and is missing.', '{count} files are too large to be backed up and are missing.', z, w), '']
	case 'konfiguration_unlesbar': return [t('komplettsicherung', 'The settings of this Nextcloud (config.php) could not be read and are missing.'), rechte()]
	case 'datenbank_fehlt': return [t('komplettsicherung', 'The database could not be backed up. Shares, calendars, contacts and accounts are missing.'), t('komplettsicherung', 'Run the backup again. If it happens again, look in the Nextcloud log.')]
	case 'nutzer_ausserhalb': return [n('komplettsicherung', 'The files of {count} account are outside the data directory and are missing.', 'The files of {count} accounts are outside the data directory and are missing.', z, w), t('komplettsicherung', 'Back up these folders separately.')]
	case 'datei_weg': return [n('komplettsicherung', '{count} file was deleted or moved during the backup.', '{count} files were deleted or moved during the backup.', z, w), '']
	case 'datei_unruhig': return [n('komplettsicherung', '{count} file kept changing during the backup. The last state read was kept.', '{count} files kept changing during the backup. The last state read was kept.', z, w), '']
	case 'bewegung': return [t('komplettsicherung', 'Files were still being moved when the backup ended. One of them may be missing.'), t('komplettsicherung', 'Back up again at a quieter time.')]
	case 'verweis': return [n('komplettsicherung', '{count} symbolic link was backed up as a link, without the files behind it.', '{count} symbolic links were backed up as links, without the files behind them.', z, w), '']
	case 'sonderdatei': return [n('komplettsicherung', '{count} special file, such as a socket, was left out.', '{count} special files, such as sockets, were left out.', z, w), '']
	case 'externer_speicher': return [n('komplettsicherung', '{count} external storage is not included, only its settings.', '{count} external storages are not included, only their settings.', z, w), t('komplettsicherung', 'Back up external storages where they are located.')]
	case 'ausgeschlossen_vorher': return [t('komplettsicherung', 'Safety copies of earlier restores were left out.'), '']
	case 'ausgeschlossen_updater': return [t('komplettsicherung', 'Working files of the Nextcloud updater were left out.'), '']
	case 'ausgeschlossen_vorschau': return [t('komplettsicherung', 'Preview images were left out. Nextcloud creates them again when needed.'), '']
	case 'ausgeschlossen_zwischenspeicher': return [t('komplettsicherung', 'Caches were left out. Nextcloud creates them again.'), '']
	case 'ausgeschlossen_arbeitsordner': return [t('komplettsicherung', 'The working folder of this app was left out.'), '']
	case 'ausgeschlossen_uploads': return [t('komplettsicherung', 'Unfinished uploads were left out.'), '']
	case 'ausgeschlossen_teiluebertragung': return [t('komplettsicherung', 'Parts of unfinished transfers were left out.'), '']
	case 'ausgeschlossen_log': return [t('komplettsicherung', 'Log files were left out.'), '']
	case 'ausgeschlossen_datenbankdatei': return [t('komplettsicherung', 'The database was backed up separately, not as a file.'), '']
	case 'ausgeschlossen_fundbuero': return [t('komplettsicherung', 'The system folder “lost+found” of the drive was left out.'), '']
	case 'kopf_erneuert': return [t('komplettsicherung', 'The key file in the storage was missing or damaged. It was written again.'), '']
	case 'index_erneuert': return [t('komplettsicherung', 'The table of contents in the storage was incomplete. It was written again.'), '']
	case 'holen_nicht_im_stand': return [n('komplettsicherung', '{count} file or folder does not exist in this backup.', '{count} files or folders do not exist in this backup.', z, w), t('komplettsicherung', 'Check the path, or try another backup.')]
	case 'holen_daten_beschaedigt': return [n('komplettsicherung', '{count} file is damaged in the backup and was not restored.', '{count} files are damaged in the backup and were not restored.', z, w), t('komplettsicherung', 'Try an older backup.')]
	case 'holen_nicht_geschrieben': return [n('komplettsicherung', '{count} file could not be written.', '{count} files could not be written.', z, w), t('komplettsicherung', 'Check the free space and the quota of the account.')]
	case 'holen_kein_platz': return [n('komplettsicherung', '{count} file was not replaced because the server does not have enough free space. The existing file was left as it is.', '{count} files were not replaced because the server does not have enough free space. The existing files were left as they are.', z, w), t('komplettsicherung', 'Free up space on the server, then restore them again.')]
	case 'ausgelassen': return [n('komplettsicherung', '{count} file or folder does not belong to Nextcloud and was not taken over.', '{count} files or folders do not belong to Nextcloud and were not taken over.', z, w), '']
	case 'holen_name_nicht_erlaubt': return [n('komplettsicherung', '{count} name is not allowed here. The file was given a similar name.', '{count} names are not allowed here. The files were given similar names.', z, w), '']
	case 'holen_anderes_vorhanden': return [n('komplettsicherung', 'In {count} place there is now something else with the same name. It was left as it is.', 'In {count} places there is now something else with the same name. It was left as it is.', z, w), t('komplettsicherung', 'Restore these files into a new folder.')]
	case 'holen_fremder_speicher': return [n('komplettsicherung', '{count} file belongs to a shared folder or external storage and was not overwritten.', '{count} files belong to a shared folder or external storage and were not overwritten.', z, w), t('komplettsicherung', 'Restore these files into a new folder.')]
	case 'holen_verweis': return [n('komplettsicherung', '{count} symbolic link was skipped.', '{count} symbolic links were skipped.', z, w), '']
	default: return [t('komplettsicherung', 'Note from the server: {code}', { code }), '']
	}
}

function rechte(): string {
	return t('komplettsicherung', 'The web server must be allowed to read everything in Nextcloud. Correct the file permissions, then back up again.')
}

/** Was eine laufende Sicherung oder Rückholung gerade tut */
export function phase(lauf: Lauf): string {
	if (lauf.abbruch) {
		return t('komplettsicherung', 'Stopping…')
	}
	switch (lauf.zustand) {
	case 'vorbereiten': return t('komplettsicherung', 'Preparing')
	case 'datenbank': return t('komplettsicherung', 'Backing up the database')
	case 'dateien': return t('komplettsicherung', 'Backing up files')
	case 'nachsehen': return t('komplettsicherung', 'Reading files again that changed in the meantime')
	case 'abschliessen': return t('komplettsicherung', 'Finishing the backup')
	case 'aufraeumen': return t('komplettsicherung', 'The backup is saved. Checking it and removing old ones')
	case 'holen': return t('komplettsicherung', 'Restoring files')
	default: return t('komplettsicherung', 'Working')
	}
}

/** Zustand eines Stands in einem Wort; null = alles gut */
export function standmangel(s: Stand): { art: 'fehler' | 'warnung', text: string } | null {
	if (!s.lesbar) {
		return { art: 'fehler', text: t('komplettsicherung', 'Cannot be read') }
	}
	if (s.beschaedigt) {
		return { art: 'fehler', text: t('komplettsicherung', 'Damaged') }
	}
	if (s.ungeklaert) {
		return { art: 'warnung', text: t('komplettsicherung', 'Not checked yet') }
	}
	if (s.zukunft) {
		return { art: 'warnung', text: t('komplettsicherung', 'Date is in the future') }
	}
	if (!s.vollstaendig) {
		return { art: 'warnung', text: s.luecken > 0 ? n('komplettsicherung', 'Incomplete, {count} gap', 'Incomplete, {count} gaps', s.luecken, { count: zahl(s.luecken) }) : t('komplettsicherung', 'Incomplete') }
	}
	return null
}

/** Eine andere Nextcloud führt die Ablage: nach der Übernahme anders gesagt als auf einem Server, der hier noch nie gesichert hat */
export function fremdtitel(lage: Lage): string {
	return lage.fuehrung?.getrennt || letzteSicherung(lage) !== null ? t('komplettsicherung', 'Another Nextcloud continues this backup') : t('komplettsicherung', 'This server only reads the backup')
}

/** Was „Beschädigt“ heißt, überall gleich */
export function beschaedigt(): string {
	return t('komplettsicherung', 'Damaged means: at the last check, some data of this backup was missing in the storage. Files affected by this cannot be restored from it, everything else can.')
}

/** Was „Noch nicht geprüft“ heißt, überall gleich */
export function ungeklaert(): string {
	return t('komplettsicherung', 'Data in the storage is missing or damaged. Which backups are affected is not clear yet. The next check or backup finds out. You can restore now: the backup you choose is checked before anything is changed.')
}

/** Zustimmung zu einem beschädigten Stand, beim Beginnen und beim Fortsetzen */
export function trotzdem(): string {
	return t('komplettsicherung', 'Yes, use this damaged backup. What cannot be read will be missing after the restore.')
}

/** Kennzeichen an einem Stand, den ein anderer Server geschrieben hat */
export function vonAnderem(): string {
	return t('komplettsicherung', 'From another server')
}

export function ausloeser(wer: string): string {
	switch (wer) {
	case 'zeitplan': return t('komplettsicherung', 'By schedule')
	case 'occ': return t('komplettsicherung', 'By command line')
	default: return t('komplettsicherung', 'By hand')
	}
}
