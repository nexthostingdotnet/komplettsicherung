// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Was die Oberfläche aus der Lage schließt: Schritt der Einrichtung, Zustand der Übersicht, die letzten 14 Tage. Ohne Vue und ohne Netz.
import type { Art, Einstellungen, Konfig, Lage, Lauf, NhHinweis, NhStand, Stand, Zielstand } from './typen.ts'
import { tageHer } from './format.ts'
import { t } from './l10n.ts'

const TAG = 86400
/** Wie WachJob: danach gilt die Nextcloud als nicht mehr gesichert */
const ZU_LANGE = 2 * TAG
/** Cron soll alle 5 Minuten laufen */
const CRON_STILL = 3600

/** Fehlercode: Der Stand ist beschädigt, und die ausdrückliche Zustimmung fehlt */
export const SCHADEN = 'rueckholung_stand_beschaedigt'

export type Schritt = 'speicher' | 'verbinden' | 'schluessel' | 'zeitplan' | 'fertig'

/** Wo die Einrichtung steht. Ergibt sich allein aus dem Server, deshalb geht es nach einem Abbruch an derselben Stelle weiter. */
export function schritt(lage: Lage, nh: NhStand | null): Schritt {
	if (lage.ziel === null) {
		return 'speicher'
	}
	if (!lage.eingerichtet || !lage.passt) {
		// Ein zweiter Speicher von Nexthosting wartet noch auf Zustimmung
		return nh?.wartet ? 'speicher' : 'verbinden'
	}
	if (!lage.fertig) {
		return lage.fragen.length > 0 ? 'schluessel' : 'zeitplan'
	}
	return 'fertig'
}

export type Zustand = 'nie' | 'gut' | 'alt' | 'luecken' | 'aus' | 'fremd'

/** Schreibt diese Nextcloud in die Ablage? Sonst darf sie nur ansehen und zurückholen. */
export function fuehrtHier(lage: Lage): boolean {
	return lage.fuehrung === null
}

/** Holt der wartende Zugang eine Sicherung zurück, die inzwischen eine andere Nextcloud führt? Dann ist Zustimmen auch Übernehmen. */
export function uebernimmt(lage: Lage | null, nh: NhStand | null): boolean {
	return lage?.fuehrung?.getrennt === true && nh?.wartet?.neuer_bereich === false && !nh.wartet.ersetzt_ziel
}

/** Bin ich gesichert? Es zählt nur eine vollständige Sicherung; laufende und gescheiterte Läufe ändern daran nichts. */
export function zustand(lage: Lage): Zustand {
	if (!fuehrtHier(lage)) {
		return 'fremd'
	}
	const letzte = letzteSicherung(lage)
	if (letzte === null && lage.letzte_gute === 0) {
		return 'nie'
	}
	// Eine Sicherung mit Lücken ist besser als eine alte ohne: Dann zählt, dass etwas fehlt
	if (letzte !== null && letzte.ergebnis.vollstaendig !== true && (letzte.beendet ?? 0) > lage.letzte_gute) {
		return lage.jetzt - (letzte.beendet ?? 0) > ZU_LANGE ? 'alt' : 'luecken'
	}
	if (lage.letzte_gute === 0) {
		// Es gab vollständige, aber jeder fehlt inzwischen etwas
		return 'alt'
	}
	if (lage.jetzt - lage.letzte_gute > ZU_LANGE) {
		return lage.konfig.zeitplan_an ? 'alt' : 'aus'
	}
	return 'gut'
}

/** Jüngste zu Ende gebrachte Sicherung im jetzigen Speicher, auch mit Lücken */
export function letzteSicherung(lage: Lage): Lauf | null {
	return neuester(lage.laeufe.filter((l) => l.aufgabe === 'sichern' && l.zustand === 'fertig' && l.begonnen >= lage.speicher_seit))
}

/** Gescheiterter Lauf, wenn danach keiner mehr geklappt hat */
export function letzterFehler(lage: Lage): Lauf | null {
	const l = neuester(lage.laeufe.filter((x) => x.aufgabe === 'sichern' && x.beendet !== null && x.zustand !== 'abgebrochen' && x.begonnen >= lage.speicher_seit))
	return l?.zustand === 'fehler' ? l : null
}

/** Jüngste beendete Rückholung einzelner Dateien */
export function letzteHolung(lage: Lage): Lauf | null {
	return neuester(lage.laeufe.filter((l) => l.aufgabe === 'holen' && l.beendet !== null))
}

function neuester(laeufe: Lauf[]): Lauf | null {
	return laeufe.reduce<Lauf | null>((a, b) => a === null || (b.beendet ?? 0) > (a.beendet ?? 0) ? b : a, null)
}

/** Hintergrundaufgaben von Nextcloud: „still“ = laufen nicht, „besuch“ = nur beim Öffnen von Seiten */
export function cronlage(lage: Lage): 'gut' | 'still' | 'besuch' {
	if (lage.cron.modus === 'ajax') {
		return 'besuch'
	}
	// „zuletzt“ setzt Nextcloud erst am Ende; eine lange Sicherung ist selbst der Beweis
	return !lage.arbeitet && !lage.ganz.arbeitet && lage.jetzt - lage.cron.zuletzt > CRON_STILL ? 'still' : 'gut'
}

export type Tageszustand = 'gut' | 'luecken' | 'fehler' | 'nichts'

export interface Tag {
	/** Zeitpunkt an diesem Tag, für das Datum */
	zeit: number
	zustand: Tageszustand
}

/** Die letzten $anzahl Tage, ältester zuerst. Je Tag zählt das beste Ergebnis. */
export function tage(lage: Lage, anzahl = 14): Tag[] {
	const rang: Tageszustand[] = ['nichts', 'fehler', 'luecken', 'gut']
	const aus: Tag[] = []
	for (let i = anzahl - 1; i >= 0; i--) {
		const mittag = new Date(lage.jetzt * 1000)
		mittag.setHours(12, 0, 0, 0)
		mittag.setDate(mittag.getDate() - i)
		aus.push({ zeit: mittag.getTime() / 1000, zustand: 'nichts' })
	}
	for (const l of lage.laeufe) {
		if (l.aufgabe !== 'sichern' || l.beendet === null || (l.zustand !== 'fertig' && l.zustand !== 'fehler')) {
			continue
		}
		const tag = aus[anzahl - 1 - tageHer(l.beendet, lage.jetzt)]
		const z: Tageszustand = l.zustand === 'fehler' ? 'fehler' : (l.ergebnis.vollstaendig ? 'gut' : 'luecken')
		if (tag !== undefined && rang.indexOf(z) > rang.indexOf(tag.zustand)) {
			tag.zustand = z
		}
	}
	return aus
}

/** Hinweise von Nexthosting; die offene Rechnung als Grund der Sperre steht im selben Kasten. */
export function nhHinweise(nh: NhStand | null): NhHinweis[] {
	const alle = (nh?.hinweise ?? []).map((h) => h.code === 'getrennt'
		? { ...h, text: h.text + ' ' + t('komplettsicherung', 'No more backups are made there. Connect again or use another storage.') }
		: h)
	const zahlung = alle.find((h) => h.code === 'zahlung_offen')
	if (zahlung === undefined || !alle.some((h) => h.code === 'gesperrt')) {
		return alle
	}
	return alle.filter((h) => h !== zahlung).map((h) => h.code === 'gesperrt' ? { ...h, text: h.text + ' ' + zahlung.text } : h)
}

/** Bis wann Nexthosting die Sicherungen nach dem Vertragsende noch aufhebt; null = nicht bekannt oder schon vorbei */
export function aufbewahrtBis(nh: NhStand | null, jetzt: number): number | null {
	const s = nh?.stand
	return s?.vertrag === 'beendet' && s.aufbewahrt_bis && s.aufbewahrt_bis > jetzt ? s.aufbewahrt_bis : null
}

/** Neuester Stand, mit dem sich etwas anfangen lässt; ein beschädigter nur, wenn es keinen heilen gibt */
export function neuesterStand(staende: Stand[]): Stand | null {
	const brauchbar = staende.filter((s) => s.lesbar && !s.zukunft)
	const heil = brauchbar.filter((s) => !s.beschaedigt)
	return (heil.length > 0 ? heil : brauchbar).reduce<Stand | null>((a, b) => a === null || b.zeit > a.zeit ? b : a, null)
}

/** Woher die Stände kommen: alle von hier, alle von einem anderen Server oder von beiden. Nur bei beiden muss es an jedem stehen. */
export function herkunft(staende: Stand[]): 'hier' | 'fremd' | 'gemischt' {
	const lesbar = staende.filter((s) => s.lesbar)
	const fremd = lesbar.filter((s) => s.fremd).length
	return fremd === 0 ? 'hier' : fremd === lesbar.length ? 'fremd' : 'gemischt'
}

/** Arbeitet gerade etwas, das den Speicher braucht? Dann sind Speicher und Schlüssel gesperrt. */
export function beschaeftigt(lage: Lage): boolean {
	return lage.offen !== null || lage.ganz.wartet || lage.ganz.arbeitet || lage.ganz.offen
}

/** Wie senktSchutz() in lib/Lauf/Konfig.php, das entscheidet: Solche Einstellungen gehen nur mit Passwort, und alle Admins erfahren davon. */
export function schutzSinkt(jetzt: Konfig, neu: Einstellungen): boolean {
	return (jetzt.zeitplan_an && neu.zeitplan_an === false)
		|| (jetzt.nur_anhaengen && neu.nur_anhaengen === false)
		|| Math.max(1, neu.aufbewahren_tage ?? Infinity) < jetzt.aufbewahren.tage
		|| Math.max(0, neu.aufbewahren_wochen ?? Infinity) < jetzt.aufbewahren.wochen
		|| Math.max(0, neu.aufbewahren_monate ?? Infinity) < jetzt.aufbewahren.monate
}

/** Gehen die Eingaben an einen anderen Server oder ein anderes Konto als bisher? Dann gilt das gespeicherte Passwort nicht mehr. */
export function woandershin(art: Art, bisher: Zielstand, werte: Record<string, unknown>): boolean {
	return art.bindung.some((f) => String(werte[f] ?? '').trim() !== String(bisher.werte[f] ?? '').trim())
}

/** Notfallschlüssel oder eine Gruppe daraus, so wie Menschen sie abtippen */
export function gruppe(eingabe: string): string {
	return eingabe.replace(/[\s-]/g, '').toUpperCase()
}

/** Befehl für die Kommandozeile; Teile mit Sonderzeichen in Anführungszeichen */
export function occ(befehl: Lage['befehl'], ...teile: string[]): string {
	return ['sudo', '-u', befehl.nutzer, 'php', befehl.wurzel.replace(/\/+$/, '') + '/occ', ...teile].map(schale).join(' ')
}

export function rettung(befehl: Lage['befehl'], schalter: string): string {
	const wurzel = befehl.wurzel.replace(/\/+$/, '')
	// rettung.php findet Nextcloud selbst, wenn die App in einem Ordner direkt darunter liegt (apps, custom_apps)
	const drin = befehl.rettung.startsWith(wurzel + '/') && befehl.rettung.slice(wurzel.length + 1).split('/').length === 3
	return ['sudo', '-u', befehl.nutzer, 'php', befehl.rettung, schalter, ...(drin ? [] : ['--nextcloud=' + wurzel])].map(schale).join(' ')
}

function schale(teil: string): string {
	return /^[\w./:=@-]+$/.test(teil) ? teil : '\'' + teil.replaceAll('\'', '\'\\\'\'') + '\''
}
