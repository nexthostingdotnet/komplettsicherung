// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Zahlen, Größen und Zeiten in der Sprache des Admins
import { getCanonicalLocale } from '@nextcloud/l10n'
import { n, t } from './l10n.ts'

const EINHEITEN = ['B', 'KB', 'MB', 'GB', 'TB', 'PB']

export function zahl(wert: number, stellen = 0): string {
	return new Intl.NumberFormat(getCanonicalLocale(), { maximumFractionDigits: stellen }).format(wert)
}

/** 1024er-Schritte und Kürzel wie überall in Nextcloud */
export function groesse(bytes: number, schritt = 1024): string {
	let stufe = 0
	let wert = Math.max(0, bytes)
	while (wert >= schritt && stufe < EINHEITEN.length - 1) {
		wert /= schritt
		stufe++
	}
	return zahl(wert, stufe < 2 || wert >= 100 ? 0 : 1) + '\u00A0' + EINHEITEN[stufe]
}

export function anteil(teil: number, ganz: number): number {
	return ganz > 0 ? Math.min(100, Math.max(0, Math.round(teil / ganz * 100))) : 0
}

/** In der Schreibweise der Sprache: 10% oder 10 %. In Texten als Platzhalter, ein einzelnes % läse PHP als Formatangabe. */
export function prozent(wert: number): string {
	return new Intl.NumberFormat(getCanonicalLocale(), { style: 'percent', maximumFractionDigits: 0 }).format(wert / 100)
}

function format(sekunden: number, wie: Intl.DateTimeFormatOptions): string {
	return new Intl.DateTimeFormat(getCanonicalLocale(), wie).format(new Date(sekunden * 1000))
}

export function datum(sekunden: number): string {
	return format(sekunden, { dateStyle: 'long' })
}

/** Tag im Vertrag bei Nexthosting, nach deutscher Zeit wie in der Mail und im Kundenbereich, egal wo der Browser steht */
export function vertragstag(sekunden: number): string {
	return format(sekunden, { dateStyle: 'long', timeZone: 'Europe/Berlin' })
}

export function zeitpunkt(sekunden: number): string {
	return format(sekunden, { dateStyle: 'medium', timeStyle: 'short' })
}

export function uhrzeit(sekunden: number): string {
	return format(sekunden, { timeStyle: 'short' })
}

/** Tage zwischen zwei Zeitpunkten nach dem Kalender des Browsers; positiv = $wann liegt vor $jetzt */
export function tageHer(wann: number, jetzt: number): number {
	const tag = (s: number) => {
		const d = new Date(s * 1000)
		return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()) / 86400000
	}
	return tag(jetzt) - tag(wann)
}

/** „today at 02:13“, „yesterday at …“, „tomorrow at …“, sonst Datum mit Uhrzeit. Steht mitten im Satz. */
export function wann(sekunden: number, jetzt: number): string {
	const um = { time: uhrzeit(sekunden) }
	switch (tageHer(sekunden, jetzt)) {
	case 0: return t('komplettsicherung', 'today at {time}', um)
	case 1: return t('komplettsicherung', 'yesterday at {time}', um)
	case -1: return t('komplettsicherung', 'tomorrow at {time}', um)
	default: return zeitpunkt(sekunden)
	}
}

/** Für den Anfang einer Zeile: „Today at …“ */
export function satzanfang(text: string): string {
	return text.charAt(0).toLocaleUpperCase(getCanonicalLocale()) + text.slice(1)
}

export function dauer(sekunden: number): string {
	const minuten = Math.floor(sekunden / 60)
	if (minuten < 1) {
		return t('komplettsicherung', 'less than a minute')
	}
	if (minuten < 120) {
		return n('komplettsicherung', '%n minute', '%n minutes', minuten)
	}
	const stunden = Math.floor(minuten / 60)
	return stunden < 48 ? n('komplettsicherung', '%n hour', '%n hours', stunden) : n('komplettsicherung', '%n day', '%n days', Math.floor(stunden / 24))
}

export function dateien(anzahl: number): string {
	return n('komplettsicherung', '{count} file', '{count} files', anzahl, { count: zahl(anzahl) })
}
