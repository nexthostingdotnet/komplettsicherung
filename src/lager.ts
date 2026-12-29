// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Gemeinsamer Zustand der Seite: Lage der App und Stand der Verbindung zu Nexthosting. Fragt im Takt nach, schneller, solange etwas läuft.
import type { Einstellungen, Lage, NhStand } from './typen.ts'
import { reactive, ref, type Ref } from 'vue'
import { api, type ApiFehler, fehlerAus, istAbbruch, istWeg, mitPasswort } from './api.ts'
import { t } from './l10n.ts'
import { beschaeftigt, schutzSinkt } from './logik.ts'

const SCHNELL = 2500
const LANGSAM = 30000

export const lager = reactive<{
	lage: Lage | null
	nh: NhStand | null
	/** letzter Fehler beim Nachsehen */
	fehler: ApiFehler | null
	/** seit wann Nextcloud nicht antwortet (Sekunden), null = erreichbar */
	wegSeit: number | null
}>({ lage: null, nh: null, fehler: null, wegSeit: null })

/** Notfallschlüssel, nur im Speicher dieser Seite und nur, bis er bestätigt ist */
export const schluessel: Ref<string> = ref('')

function zielkennung(l: Lage): string {
	return JSON.stringify([l.ziel?.art, l.ziel?.werte])
}

/** Jede Antwort mit „lage“ oder „stand“ (Nexthosting) ist neuer als das, was hier liegt. */
export function uebernehmen<T>(antwort: T): T {
	const a = antwort as { lage?: Lage }
	if (a.lage) {
		const vorher = lager.lage
		lager.lage = a.lage
		// Anderer Speicher: Ob es der von Nexthosting ist, weiß nur dessen Stand
		if (vorher !== null && zielkennung(vorher) !== zielkennung(a.lage)) {
			nhLaden()
		}
	}
	return antwort
}

export async function laden(): Promise<void> {
	try {
		uebernehmen(await api('get', 'api/lage'))
		lager.fehler = null
		lager.wegSeit = null
	} catch (e) {
		const f = fehlerAus(e)
		lager.fehler = f
		lager.wegSeit = istWeg(f) ? lager.wegSeit ?? Date.now() / 1000 : null
	}
}

/** Was den Schutz senkt, geht über den eigenen Weg mit Passwortabfrage; der gewöhnliche lehnt es ab. */
export async function einstellen(werte: Einstellungen): Promise<Lage> {
	const daten = { ...werte }
	const a = lager.lage !== null && schutzSinkt(lager.lage.konfig, werte)
		? await mitPasswort((post) => post<{ lage: Lage }>('api/einstellungen/senken', daten))
		: await api<{ lage: Lage }>('put', 'api/einstellungen', daten, true)
	return uebernehmen(a).lage
}

export async function nhLaden(): Promise<void> {
	try {
		lager.nh = (await api<{ stand: NhStand }>('get', 'nexthosting/stand')).stand
	} catch {
		// Ohne Auskunft zeigt die Seite Nexthosting als nicht verbunden; alles andere geht trotzdem
	}
}

/** Fehler der Nexthosting-Aufrufe bringen den neuen Stand mit */
export function nhUebernehmen(daten: { stand?: unknown }): void {
	if (typeof daten.stand === 'object' && daten.stand !== null) {
		lager.nh = daten.stand as NhStand
	}
}

let uhr: ReturnType<typeof setTimeout> | undefined
let takt = false
/** Noch so viele schnelle Runden, nachdem etwas fertig wurde: Die erste Antwort danach kann noch alte Prüfzahlen tragen. */
let nachlauf = 0

async function runde(): Promise<void> {
	const l = lager.lage
	// Ohne echten Cron arbeitet Nextcloud nur bei Seitenaufrufen: Dann treibt die offene Seite die Sicherung voran
	if (l !== null && l.offen !== null && !l.arbeitet && l.cron.modus === 'ajax' && !document.hidden) {
		await api('post', 'api/sicherung/weiter').then(uebernehmen, () => undefined)
	}
	if (!document.hidden || lager.wegSeit !== null) {
		await laden()
	}
	planen()
}

function planen(): void {
	clearTimeout(uhr)
	if (takt) {
		if (lager.wegSeit !== null || (lager.lage !== null && beschaeftigt(lager.lage))) {
			nachlauf = 3
		}
		uhr = setTimeout(runde, nachlauf-- > 0 ? SCHNELL : LANGSAM)
	}
}

function sichtbar(): void {
	if (!document.hidden) {
		clearTimeout(uhr)
		runde()
	}
}

export function taktStarten(): () => void {
	takt = true
	planen()
	document.addEventListener('visibilitychange', sichtbar)
	return () => {
		takt = false
		clearTimeout(uhr)
		document.removeEventListener('visibilitychange', sichtbar)
	}
}

export interface Aktion {
	laeuft: Ref<boolean>
	fehler: Ref<ApiFehler | null>
	/** Führt aus und merkt sich den Fehler; true = geklappt. Während einer Aktion wird eine zweite nicht begonnen. */
	tun: (was: () => Promise<unknown>) => Promise<boolean>
}

export function nutzeAktion(): Aktion {
	const laeuft = ref(false)
	const fehler = ref<ApiFehler | null>(null) as Ref<ApiFehler | null>
	const tun = async (was: () => Promise<unknown>) => {
		if (laeuft.value) {
			return false
		}
		laeuft.value = true
		fehler.value = null
		try {
			await was()
			planen()
			return true
		} catch (e) {
			const f = fehlerAus(e)
			nhUebernehmen(f.daten)
			fehler.value = istAbbruch(f) ? null : f
			return false
		} finally {
			laeuft.value = false
		}
	}
	return { laeuft, fehler, tun }
}

/** Zusatz ?nexthosting=… in der Adresse: Der Browser kommt gerade vom Shop zurück. */
export const rueckkehr = ref<'' | 'zurueck' | 'unbekannt'>('')

export function rueckkehrLesen(): void {
	const u = new URL(window.location.href)
	const wert = u.searchParams.get('nexthosting')
	if (wert === null) {
		return
	}
	rueckkehr.value = wert === 'zurueck' ? 'zurueck' : 'unbekannt'
	u.searchParams.delete('nexthosting')
	window.history.replaceState(window.history.state, '', u)
}

/** In diesem Durchgang wurde eine vorhandene Sicherung geöffnet: Dann bietet der letzte Schritt auch das Zurückholen an. */
export const geoeffnet = ref(false)

/** Name des eingetragenen Speichers, wie der Admin ihn gewählt hat; technisch ist der von Nexthosting auch nur S3 */
export function speichername(): string {
	return lager.nh?.verbindung?.ziel_aktiv ? t('komplettsicherung', 'Storage from Nexthosting') : lager.lage?.ziel?.titel ?? ''
}
