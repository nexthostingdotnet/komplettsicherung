// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Aufrufe der App (lib/Controller). Fehler kommen als {fehler: Code, text: Satz}; der Satz ist übersetzt und zum Anzeigen gedacht.
import axios, { isAxiosError } from '@nextcloud/axios'
import { addPasswordConfirmationInterceptors, PwdConfirmationMode, withStrictPasswordConfirmation } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'
import { t } from './l10n.ts'

export const APP = 'komplettsicherung'

addPasswordConfirmationInterceptors(axios)

export class ApiFehler extends Error {

	code: string
	status: number
	/** Antwort des Speichers, unübersetzt */
	server: string
	felder: Record<string, string>
	daten: Record<string, unknown>

	constructor(code: string, status: number, text: string, daten: Record<string, unknown> = {}) {
		super(text)
		this.code = code
		this.status = status
		this.daten = daten
		this.server = typeof daten.server === 'string' ? daten.server : ''
		this.felder = typeof daten.felder === 'object' && daten.felder !== null ? daten.felder as Record<string, string> : {}
	}

}

/** Nextcloud ist gerade nicht erreichbar, etwa im Wartungsmodus. */
export function istWeg(e: ApiFehler): boolean {
	return e.code === 'netz' || e.code === 'wartung'
}

/** Der Admin hat die Passwortabfrage geschlossen: Es ist nichts passiert und nichts zu melden. */
export function istAbbruch(e: unknown): boolean {
	return e instanceof ApiFehler && e.code === 'abgebrochen'
}

export function fehlerAus(e: unknown): ApiFehler {
	if (e instanceof ApiFehler) {
		return e
	}
	if (!isAxiosError(e)) {
		// Einzige andere Ausnahme auf diesem Weg: PasswordConfirmationCancelledError
		if (e instanceof Error && /cancel/i.test(e.name + e.message)) {
			return new ApiFehler('abgebrochen', 0, '')
		}
		return new ApiFehler('browser', 0, t('komplettsicherung', 'Something went wrong in the browser. Reload the page and try again.'))
	}
	const status = e.response?.status ?? 0
	const roh: unknown = e.response?.data
	const d = typeof roh === 'object' && roh !== null ? roh as Record<string, unknown> : {}
	if (typeof d.fehler === 'string' && typeof d.text === 'string') {
		return new ApiFehler(d.fehler, status, d.text, d)
	}
	if (status === 401 || status === 412) {
		return new ApiFehler('abgemeldet', status, t('komplettsicherung', 'Your session has expired. Reload the page and sign in again.'))
	}
	if (status === 403) {
		return new ApiFehler('verboten', status, t('komplettsicherung', 'This is only possible as an administrator and with the correct password.'))
	}
	if (status === 429) {
		return new ApiFehler('zu_oft', status, t('komplettsicherung', 'Too many attempts. Wait a few minutes and try again.'))
	}
	if (status === 503) {
		return new ApiFehler('wartung', status, t('komplettsicherung', 'Nextcloud is in maintenance mode.'))
	}
	if (status === 0 || status === 502 || status === 504) {
		return new ApiFehler('netz', status, t('komplettsicherung', 'Nextcloud does not respond. Check your connection and try again.'))
	}
	return new ApiFehler('server', status, t('komplettsicherung', 'Nextcloud reports an error. Details are in the Nextcloud log.'))
}

type Methode = 'get' | 'post' | 'put'

async function rufen<T>(kunde: typeof axios, methode: Methode, pfad: string, daten: Record<string, unknown>, bestaetigt: boolean): Promise<T> {
	const url = generateUrl('/apps/' + APP + '/' + pfad)
	const mehr = bestaetigt ? { confirmPassword: PwdConfirmationMode.Lax } : {}
	try {
		const r = methode === 'get' ? await kunde.get(url, { params: daten, ...mehr }) : await kunde[methode](url, daten, mehr)
		return r.data as T
	} catch (e) {
		throw fehlerAus(e)
	}
}

/** „bestaetigt“: Der Admin muss in den letzten Minuten sein Passwort eingegeben haben. */
export function api<T = unknown>(methode: Methode, pfad: string, daten: Record<string, unknown> = {}, bestaetigt = false): Promise<T> {
	return rufen<T>(axios, methode, pfad, daten, bestaetigt)
}

export type StrengerRuf = <T = unknown>(pfad: string, daten?: Record<string, unknown>) => Promise<T>

/**
 * Streng geschützte Aufrufe, auch mehrere, mit einer einzigen Passwortabfrage. Der Dialog schließt, sobald das Passwort stimmt; die
 * Aufrufe selbst dürfen danach dauern.
 */
export async function mitPasswort<T>(tun: (post: StrengerRuf) => Promise<T>): Promise<T> {
	try {
		return await withStrictPasswordConfirmation((kunde) => tun((pfad, daten = {}) => rufen(kunde as typeof axios, 'post', pfad, daten, false)))
	} catch (e) {
		throw fehlerAus(e)
	}
}
