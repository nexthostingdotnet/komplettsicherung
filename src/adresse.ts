// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Adresse hinter dem „#“: #/backups/<Stand>/<Ordner>. So gehen Zurück, Neu laden und Lesezeichen.
import { ref } from 'vue'

export type Seite = 'overview' | 'backups' | 'restore' | 'storage' | 'settings'

export interface Ort {
	seite: Seite
	/** Stand bei backups und restore */
	stand: string
	/** Ordner im Stand */
	pfad: string
}

const SEITEN: Seite[] = ['overview', 'backups', 'restore', 'storage', 'settings']

function lesbar(teil: string): string {
	try {
		return decodeURIComponent(teil)
	} catch {
		return ''
	}
}

export function lesen(hash: string): Ort {
	const [seite = '', stand = '', ...pfad] = hash.replace(/^#?\/?/, '').split('/')
	return {
		seite: SEITEN.find((s) => s === seite) ?? 'overview',
		stand: /^[\w-]+$/.test(stand) ? stand : '',
		pfad: pfad.map(lesbar).join('/'),
	}
}

export function adresse(seite: Seite, stand = '', pfad = ''): string {
	return '#/' + [seite, ...(stand === '' ? [] : [stand, ...(pfad === '' ? [] : pfad.split('/').map(encodeURIComponent))])].join('/')
}

export const ort = ref<Ort>(lesen(typeof window === 'undefined' ? '' : window.location.hash))

export function gehe(seite: Seite, stand = '', pfad = ''): void {
	window.location.hash = adresse(seite, stand, pfad)
}

export function mithoeren(): () => void {
	const neu = () => {
		ort.value = lesen(window.location.hash)
	}
	window.addEventListener('hashchange', neu)
	neu()
	return () => window.removeEventListener('hashchange', neu)
}
