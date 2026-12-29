// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Pfade im Stand, Adressen hinter dem „#“, Zahlen und Zeiten
import { describe, expect, it } from 'vitest'
import { adresse, lesen } from '../adresse.ts'
import { anteil, dauer, groesse, prozent, satzanfang, tageHer, wann } from '../format.ts'
import { besitzer, eigene, eltern, kannAnOrt, lesbar, sortiert, titel, weg } from '../pfade.ts'
import { JETZT, STUNDE, TAG } from './muster.ts'

/** „daten/anna/files/\xFFx“, kein gültiges UTF-8 */
const KRUMM = 'base64:' + btoa('daten/anna/files/\xFFx')

describe('pfade', () => {
	it('beschriftet die festen Ordner verständlich und lässt eigene Namen in Ruhe', () => {
		expect(titel('daten')).toBe('Accounts and their files')
		expect(titel('apps/0')).toBe('Apps')
		expect(titel('apps/1')).toBe('Apps (folder 2)')
		expect(titel('daten/appdata_abc')).toBe('Internal data of Nextcloud')
		expect(titel('daten/anna', 'anna', 'Anna Berger')).toBe('Anna Berger (anna)')
		expect(titel('daten/anna', 'anna', 'anna')).toBe('anna')
		expect(titel('daten/anna/files_trashbin')).toBe('Deleted files')
		expect(titel('daten/anna/files/files')).toBe('files')
	})

	it('führt den Weg nach oben, bei Apps ohne den Ordner, den es nicht gibt', () => {
		expect(weg('')).toEqual([])
		expect(weg('daten/anna/files').map((k) => k.pfad)).toEqual(['daten', 'daten/anna', 'daten/anna/files'])
		expect(weg('apps/0/mail').map((k) => k.titel)).toEqual(['Apps', 'mail'])
		expect(eltern('apps/0')).toBe('')
		expect(eltern('apps/0/mail')).toBe('apps/0')
		expect(eltern('daten')).toBe('')
	})

	it('zeigt Namen, die kein UTF-8 sind, und verliert dabei den Pfad nicht', () => {
		expect(lesbar(KRUMM)).toBe('daten/anna/files/\uFFFDx')
		expect(lesbar('base64:!!')).toBe('base64:!!')
		expect(weg(KRUMM)).toEqual([{ pfad: KRUMM, titel: '\uFFFDx' }])
		expect(besitzer(KRUMM)).toBe('anna')
	})

	it('erlaubt den alten Ort nur für Dateien eines Kontos', () => {
		expect(kannAnOrt(['daten/anna/files/a', 'daten/jonas/files'])).toBe(true)
		expect(kannAnOrt(['daten/anna'])).toBe(true)
		expect(kannAnOrt(['daten/anna/files/a', 'daten/anna/files_trashbin/b'])).toBe(false)
		expect(kannAnOrt(['daten/appdata_x'])).toBe(false)
		expect(kannAnOrt(['apps/0/mail'])).toBe(false)
		expect(kannAnOrt([])).toBe(false)
		expect(eigene(['daten/anna/files_versions/a'])).toBe(true)
		expect(eigene(['themes'])).toBe(false)
	})

	it('ordnet Ordner zuerst und Zahlen nach ihrem Wert', () => {
		const e = (name: string, art: 'datei' | 'ordner', konto: string | null = null) => ({ name, art, konto, pfad: name, groesse: 0, mtime: 0, zahl: 0 })
		expect(sortiert([e('b10', 'datei'), e('B2', 'datei'), e('z', 'ordner'), e('u7', 'ordner', 'Anna')]).map((x) => x.name)).toEqual(['u7', 'z', 'B2', 'b10'])
	})
})

describe('adresse', () => {
	it('kommt mit jedem Dateinamen hin und zurück', () => {
		const pfad = 'daten/anna/files/100 % #1?/ä&b'
		const a = adresse('backups', '20261223020027-8d3f', pfad)
		expect(a).not.toMatch(/[ ?]|#.*#/)
		expect(lesen(a)).toEqual({ seite: 'backups', stand: '20261223020027-8d3f', pfad })
		expect(lesen(adresse('backups', 's', KRUMM)).pfad).toBe(KRUMM)
	})

	it('fällt bei Unsinn auf die Übersicht zurück', () => {
		expect(lesen('')).toEqual({ seite: 'overview', stand: '', pfad: '' })
		expect(lesen('#/gibtsnicht/x')).toEqual({ seite: 'overview', stand: 'x', pfad: '' })
		expect(lesen('#/backups/<b>/%E0%A4%A')).toEqual({ seite: 'backups', stand: '', pfad: '' })
	})
})

describe('format', () => {
	it('schreibt Prozente nach der Sprache', () => {
		expect(prozent(10)).toBe('10%')
	})

	it('nennt Größen wie Nextcloud, in Schritten von 1024', () => {
		expect([0, 1023, 1024, 1536 * 1024, 159 * 1024 ** 2, 2 ** 40 * 1.5].map((b) => groesse(b).replace('\u00A0', ' '))).toEqual(['0 B', '1,023 B', '1 KB', '1.5 MB', '159 MB', '1.5 TB'])
		expect(groesse(-5)).toBe(groesse(0))
		expect(groesse(1e12, 1000).replace('\u00A0', ' ')).toBe('1 TB')
	})

	it('bleibt bei Anteilen zwischen 0 und 100', () => {
		expect([anteil(1, 0), anteil(50, 200), anteil(300, 200)]).toEqual([0, 25, 100])
	})

	it('sagt heute, gestern und morgen nach dem Kalender, nicht nach 24 Stunden', () => {
		expect(wann(JETZT - 11 * STUNDE, JETZT)).toMatch(/^today at /)
		expect(wann(JETZT - 13 * STUNDE, JETZT)).toMatch(/^yesterday at /)
		expect(wann(JETZT + 13 * STUNDE, JETZT)).toMatch(/^tomorrow at /)
		expect(wann(JETZT - 3 * TAG, JETZT)).toMatch(/2026/)
		expect(tageHer(JETZT - 13 * STUNDE, JETZT)).toBe(1)
		expect(satzanfang(wann(JETZT, JETZT))).toMatch(/^Today/)
	})

	it('rundet Dauern ab', () => {
		expect([30, 60, 7199, 7200, 47 * STUNDE, 49 * STUNDE].map(dauer)).toEqual(['less than a minute', '1 minute', '119 minutes', '2 hours', '47 hours', '2 days'])
	})
})
