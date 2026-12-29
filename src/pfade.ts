// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Pfade im Stand: „daten/<Konto>/files/…“, „apps/<Nr>/…“, „themes/…“. Namen, die kein gültiges UTF-8 sind, stehen als base64:… darin.
import type { Eintrag } from './typen.ts'
import { t } from './l10n.ts'

const VORSATZ = 'base64:'

/** Ganzer Pfad base64:…: Die Bytes lesbar machen, ungültige als „�“ */
export function lesbar(pfad: string): string {
	if (!pfad.startsWith(VORSATZ)) {
		return pfad
	}
	try {
		const roh = atob(pfad.slice(VORSATZ.length))
		return new TextDecoder().decode(Uint8Array.from(roh, (z) => z.charCodeAt(0)))
	} catch {
		return pfad
	}
}

/** Übergeordneter Ordner als Text; leer = ganz oben. „apps/0“ ist selbst ein oberster Ordner (Nextcloud kann mehrere App-Ordner haben). */
export function eltern(pfad: string): string {
	if (/^apps\/\d+$/.test(pfad)) {
		return ''
	}
	return pfad.includes('/') ? pfad.slice(0, pfad.lastIndexOf('/')) : ''
}

/** Beschriftung eines Ordners oder einer Datei an ihrer Stelle */
export function titel(pfad: string, name = '', konto: string | null = null): string {
	const teile = lesbar(pfad).split('/')
	const eigen = name || (teile[teile.length - 1] ?? '')
	if (teile.length === 1) {
		switch (teile[0]) {
		case 'daten': return t('komplettsicherung', 'Accounts and their files')
		case 'themes': return t('komplettsicherung', 'Themes')
		}
	}
	if (teile[0] === 'apps' && teile.length === 2) {
		return teile[1] === '0' ? t('komplettsicherung', 'Apps') : t('komplettsicherung', 'Apps (folder {number})', { number: String(Number(teile[1]) + 1) })
	}
	if (teile[0] === 'daten' && teile.length === 2 && eigen.startsWith('appdata_')) {
		return t('komplettsicherung', 'Internal data of Nextcloud')
	}
	if (teile[0] === 'daten' && teile.length === 2) {
		return konto !== null && konto !== '' && konto !== eigen ? konto + ' (' + eigen + ')' : eigen
	}
	if (teile[0] === 'daten' && teile.length === 3) {
		switch (teile[2]) {
		case 'files': return t('komplettsicherung', 'Files')
		case 'files_trashbin': return t('komplettsicherung', 'Deleted files')
		case 'files_versions': return t('komplettsicherung', 'Old versions')
		}
	}
	return eigen
}

/** Weg nach oben, für die Brotkrumen. Der erste Eintrag ist die Wurzel. */
export function weg(pfad: string): { pfad: string, titel: string }[] {
	const teile = pfad === '' || pfad.startsWith(VORSATZ) ? [] : pfad.split('/')
	const aus = teile.map((_, i) => {
		const p = teile.slice(0, i + 1).join('/')
		return { pfad: p, titel: titel(p) }
	})
	if (teile[0] === 'apps') {
		aus.shift()
	}
	if (pfad.startsWith(VORSATZ)) {
		aus.push({ pfad, titel: titel(pfad) })
	}
	return aus
}

/** Konto, dem ein Pfad gehört; null = keinem (Apps, Themes, Verwaltungsordner) */
export function besitzer(pfad: string): string | null {
	const teile = lesbar(pfad).split('/')
	return teile[0] === 'daten' && teile.length > 1 && !(teile[1] ?? '').startsWith('appdata_') ? teile[1] ?? null : null
}

/** Nur Dateien eines Kontos selbst können an ihren alten Ort zurück, nicht Papierkorb oder Versionen. */
export function kannAnOrt(pfade: string[]): boolean {
	return pfade.length > 0 && pfade.every((p) => /^daten\/[^/]+(\/files(\/.*)?)?$/s.test(lesbar(p)) && besitzer(p) !== null)
}

export function eigene(pfade: string[]): boolean {
	return pfade.length > 0 && pfade.every((p) => besitzer(p) !== null)
}

/** Ordner zuerst, dann nach Beschriftung wie in der Dateien-App */
export function sortiert(eintraege: Eintrag[]): Eintrag[] {
	const vergleich = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' })
	return [...eintraege].sort((a, b) => Number(b.art === 'ordner') - Number(a.art === 'ordner') || vergleich.compare(a.konto ?? a.name, b.konto ?? b.name))
}
