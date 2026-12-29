// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Probleme auf der Übersicht und die Sätze zu den Codes des Kerns
/// <reference types="vite/client" />
import { describe, expect, it } from 'vitest'
import { hinweis, phase, standmangel } from '../hinweise.ts'
import { wann } from '../format.ts'
import { aufbewahrtBis } from '../logik.ts'
import { probleme } from '../probleme.ts'
import type { Lage } from '../typen.ts'
import { JETZT, lage, lauf, nh, stand, STUNDE, TAG } from './muster.ts'

const codes = (l = lage(), n = nh()) => probleme(l, n).map((p) => p.code)

describe('probleme', () => {
	it('schweigt, wenn alles gut ist', () => {
		expect(probleme(lage(), null)).toEqual([])
	})

	it('nennt das Dringendste zuerst und zu jedem Fehler einen Weg', () => {
		const l = lage({
			cron: { modus: 'cron', zuletzt: JETZT - 3 * STUNDE },
			fragen: [1],
			laeufe: [lauf({ zustand: 'fehler', fehler_text: 'Storage is full.' })],
			speicher: { belegt: 95, gesamt: 100 },
			verschluesselung: true,
			ganz: { ...lage().ganz, offen: true, zustand: 'umschalten' },
		})
		const p = probleme(l, null)
		expect(p.map((x) => x.code)).toEqual(['ganz_offen', 'cron_still', 'lauf', 'schluessel', 'platz', 'verschluesselung'])
		expect(p.filter((x) => x.art === 'error').every((x) => x.weiter !== null)).toBe(true)
		expect(p[2]?.text).toContain('Storage is full.')
	})

	describe('Vertrag bei Nexthosting beendet', () => {
		const bis = JETZT + 20 * TAG
		const fortsetzen = 'https://nexthosting.net/account/nextcloud-verbindungen/fortsetzen'
		const vertrag = (art: 'aktiv' | 'beendet', mehr: object = {}) => nh({
			zustand: 'verbunden',
			verbindung: { seit: 1, konto: null, bereich: 'x', neuer_bereich: true, ziel_aktiv: true },
			stand: { abgerufen: JETZT, status: 'verbunden', grund: '', konto: null, belegt: null, speicher: null, vertrag: art, endet_am: null, aufbewahrt_bis: art === 'beendet' ? bis : null, zahlung_offen_seit: null, adressen: {} },
			hinweise: art === 'beendet' ? [{ code: 'beendet', art: 'fehler', text: 'The storage contract has ended.', adresse: fortsetzen }] : [],
			...mehr,
		})
		const gescheitert = (fehler: string) => lage({ laeufe: [lauf({ zustand: 'fehler', fehler, fehler_text: 'The provider has locked the storage.' })] })

		it('führt zum Fortsetzen und nennt die gescheiterte Sicherung nicht extra', () => {
			for (const f of ['gesperrt', 'anmeldung', 'rechte']) {
				const p = probleme(gescheitert(f), vertrag('beendet'))
				expect(p.map((x) => x.code), 'ein gesperrter Speicher ist kein Schaden').toEqual(['nh_beendet'])
				expect(p[0]?.weiter).toEqual({ titel: 'Resume the storage', adresse: fortsetzen })
			}
			expect(codes(gescheitert('datenverzeichnis'), vertrag('beendet')), 'andere Fehler bleiben stehen').toEqual(['lauf', 'nh_beendet'])
		})

		it('führt ohne Adresse zum Speicher', () => {
			const p = probleme(lage(), vertrag('beendet', { hinweise: [{ code: 'beendet', art: 'fehler', text: 'Ended.', adresse: null }] }))
			expect(p[0]?.weiter?.adresse).toBe('#/storage')
		})

		it('beruhigt nach dem Fortsetzen, bis die nächste Sicherung gelaufen ist', () => {
			const p = probleme(gescheitert('gesperrt'), vertrag('aktiv'))
			expect(p).toMatchObject([{ code: 'lauf', art: 'warning', weiter: null }])
			expect(p[0]?.rat).toContain('runs by itself')
			expect(probleme(gescheitert('verbindung'), vertrag('aktiv'))[0]?.art).toBe('error')
			expect(codes(lage(), vertrag('aktiv'))).toEqual([])
		})

		it('nennt nur ein Datum, das noch kommt', () => {
			expect(aufbewahrtBis(vertrag('beendet'), JETZT)).toBe(bis)
			expect(aufbewahrtBis(vertrag('beendet'), bis)).toBeNull()
			expect(aufbewahrtBis(vertrag('aktiv'), JETZT)).toBeNull()
			expect(aufbewahrtBis(null, JETZT)).toBeNull()
		})
	})

	it('meldet Schäden aus allen drei Prüfungen zusammen', () => {
		const p = probleme(lage({ pruefung: { auflistung: { zeit: 1, packs: 9, fehlend: 1, falsch: 2, fremd: 5, stand_fehlt: 1 }, lesen: { zeit: 1, packs: 3, fehler: 1 } } }), null)
		expect(p.map((x) => x.code)).toEqual(['schaden', 'stand_fehlt'])
		expect(p[0]?.text).toContain('4 missing or damaged items')
		expect(p.map((x) => x.art), 'ein verschwundener Stand hält das Löschen auf').toEqual(['error', 'error'])
	})

	it('meldet einen Schaden schon, bevor feststeht, welche Stände er trifft', () => {
		const mit = (offen: boolean, mehr = {}) => probleme(lage({ pruefung: { staende: { beschaedigt: 0, offen }, ...mehr } as never }), null)
		expect(mit(false)).toEqual([])
		expect(mit(true)).toMatchObject([{ code: 'schaden', art: 'error', weiter: { adresse: '#/backups' } }])
		expect(mit(true, { lesen: { zeit: 1, packs: 3, fehler: 2 } })).toHaveLength(1)
	})

	it('rät am vollen Speicher nur dann zu weniger Sicherungen, wenn das auch Platz macht', () => {
		const gut = { beschaedigt: 0, offen: false, wenig_heile: false, gesperrt: [] }
		const rat = (staende: object, mehr: Partial<Lage> = {}) => {
			const knapp = lage({ speicher: { belegt: 95, gesamt: 100 }, pruefung: { staende: { ...gut, ...staende } }, ...mehr })
			const platz = (l: Lage) => probleme(l, null).filter((x) => x.code === 'lauf' || x.code === 'platz')
			const davor = platz(knapp)
			const voll = platz({ ...knapp, laeufe: [lauf({ zustand: 'fehler', fehler: 'voll', fehler_text: 'The storage is full.' })] })
			expect(davor.map((x) => x.code)).toEqual(['platz'])
			expect(voll.map((x) => x.code), 'voll und fast voll ist eine Sache').toEqual(['lauf'])
			expect(davor[0]?.rat, 'die Warnung davor rät dasselbe').toBe(voll[0]?.rat)
			return voll[0]?.rat
		}
		const regeln = (tage: number, wochen: number, monate: number, nurAnhaengen = false) => ({ konfig: { ...lage().konfig, aufbewahren: { tage, wochen, monate }, nur_anhaengen: nurAnhaengen } })
		expect(rat({})).toBe('Get more space or keep fewer backups.')
		expect(rat({ beschaedigt: 2 }), 'drei heile gibt es noch').toBe('Get more space or keep fewer backups.')
		expect(rat({ offen: true })).toBe('Get more space or keep fewer backups.')
		expect(rat({ beschaedigt: 2, wenig_heile: true })).toContain('Data in the storage is damaged')
		expect(rat({ wenig_heile: true }), 'es gibt erst zwei').toBe('Get more space.')
		expect(rat({}, { letzte_gute: 0 }), 'es gibt noch keine').toBe('Get more space.')
		expect(rat({}, regeln(3, 0, 0)), 'weniger geht nicht').toBe('Get more space.')
		expect(rat({}, regeln(3, 0, 1))).toBe('Get more space or keep fewer backups.')
		expect(rat({}, regeln(7, 4, 6, true))).toContain('set to remove nothing')
		const bis = (tage: number) => ({ beschaedigt: 1, gesperrt: [{ id: 's1', zeit: JETZT - 90 * TAG, bis: JETZT + tage * TAG, weg: false }] })
		expect(rat(bis(3))).toMatch(/keep fewer backups\. Until .+, data of a damaged or missing backup is kept/)
		expect(rat(bis(-1)), 'die Frist ist um').toBe('Get more space or keep fewer backups.')
		expect(rat(bis(9999)), 'von einer neueren Fassung der App').toBe('Get more space.')
	})

	it('nennt Stände, die das Löschen aufhalten, mit Datum und Frist', () => {
		const mit = (gesperrt: object[], fehlt = 0) => probleme(lage({ pruefung: { auflistung: { zeit: 1, packs: 9, fehlend: 0, falsch: 0, fremd: 0, stand_fehlt: fehlt }, staende: { beschaedigt: 0, offen: false, wenig_heile: false, gesperrt } } as never }), null)
		const s = (zeit: number, bis: number, weg = false) => ({ id: 's' + zeit, zeit: JETZT - zeit * TAG, bis: JETZT + bis * TAG, weg })
		const eins = mit([s(90, 5)])
		expect(eins).toMatchObject([{ code: 'unlesbar', art: 'error', weiter: { adresse: '#/storage' } }])
		expect(eins[0]?.text).toContain(wann(JETZT - 90 * TAG, JETZT))
		expect(eins[0]?.rat).toContain(wann(JETZT + 5 * TAG, JETZT))
		const viele = mit([s(90, 5), s(60, 9), s(30, 2), s(1, 3)])
		expect(viele[0]?.text).toContain('Parts of 4 backups')
		expect(viele[0]?.text).toMatch(/; .+; .+ …$/)
		expect(viele[0]?.text, 'die neuesten zuerst').not.toContain(wann(JETZT - 90 * TAG, JETZT))
		expect(viele[0]?.rat, 'die späteste Frist').toContain(wann(JETZT + 9 * TAG, JETZT))
		expect(mit([s(90, -1)]), 'danach hält er nichts mehr auf').toEqual([])
		const weg = mit([s(90, 5, true)], 1)
		expect(weg.map((x) => x.code)).toEqual(['stand_fehlt'])
		expect(weg[0]?.rat).toContain(wann(JETZT + 5 * TAG, JETZT))
		expect(mit([s(90, -1, true)], 1)[0]?.rat).toBe('Check who else has access to the storage.')
	})

	it('macht aus einem Schaden einen Hinweis: was fehlt, wen es trifft, bis wann etwas zu retten ist', () => {
		const gesperrt = [{ id: 's1', zeit: JETZT - 9 * TAG, bis: JETZT + 5 * TAG, weg: false }]
		const p = probleme(lage({ pruefung: { auflistung: { zeit: 1, packs: 9, fehlend: 2, falsch: 0, fremd: 0, stand_fehlt: 0 }, staende: { beschaedigt: 1, offen: false, wenig_heile: false, gesperrt } } }), null)
		expect(p).toMatchObject([{ code: 'schaden', art: 'error', weiter: { adresse: '#/storage' } }])
		expect(p[0]?.text).toMatch(/2 missing or damaged items in the storage\. Parts of 1 backup can/)
		expect(p[0]?.rat).toContain('Until ' + wann(JETZT + 5 * TAG, JETZT))
		expect(p[0]?.folge).toContain('The next backup reads all files again')
		const offen = probleme(lage({ pruefung: { staende: { beschaedigt: 1, offen: true, wenig_heile: false, gesperrt } } }), null)
		expect(offen).toHaveLength(1)
		expect(offen[0]?.text, 'ein betroffener Stand steht ja fest').not.toContain('not clear yet')
	})

	it('sagt den vollen Speicher nur einmal, wenn Nexthosting es schon sagt', () => {
		const n = nh({ zustand: 'verbunden', verbindung: { seit: 1, konto: 'K', bereich: 'b', neuer_bereich: true, ziel_aktiv: true }, hinweise: [{ code: 'platz', art: 'warnung', text: 'Full soon', adresse: null }] })
		expect(codes(lage({ speicher: { belegt: 95, gesamt: 100 } }), n)).toEqual(['nh_platz'])
		expect(codes(lage({ laeufe: [lauf({ zustand: 'fehler', fehler: 'voll' })], speicher: { belegt: 95, gesamt: 100 } }), n)).toEqual(['lauf'])
	})

	it('lässt Hinweise von Nexthosting weg, wenn die Sicherungen woanders liegen', () => {
		const n = nh({ zustand: 'verbunden', verbindung: { seit: 1, konto: 'K', bereich: 'b', neuer_bereich: true, ziel_aktiv: false }, hinweise: [{ code: 'platz', art: 'warnung', text: 'Full soon', adresse: null }] })
		expect(codes(lage(), n)).toEqual([])
		expect(codes(lage(), { ...n, zustand: 'getrennt', verbindung: null, hinweise: [{ code: 'getrennt', art: 'fehler', text: 'Disconnected', adresse: null }] })).toEqual(['nh_getrennt'])
	})

	it('wiederholt die Übernahme durch eine andere Nextcloud nicht, die schon ganz oben steht', () => {
		const laeufe = [lauf({ zustand: 'fehler', fehler: 'anderer_server', fehler_text: 'Another Nextcloud.' })]
		const n = nh({ zustand: 'getrennt', hinweise: [{ code: 'getrennt', art: 'fehler', text: 'Disconnected', adresse: null }] })
		const fuehrung = { getrennt: true, text: 'x', ansehen: '', folgen: 'y', besitzstand: 'b1' }
		expect(codes(lage({ laeufe, fuehrung }), n)).toEqual([])
		expect(codes(lage({ laeufe }), n), 'wieder übernommen').toEqual(['nh_getrennt'])
	})

	it('erinnert an den Speicher von Nexthosting, der noch auf die Bestätigung wartet', () => {
		const n = nh({ zustand: 'wartet', wartet: { id: 'x', konto: 'K', passwort: false, bereich: 'b', gruende: [], ersetzt_ziel: true, schritte: [], seit: 1, neuer_bereich: true } })
		expect(probleme(lage(), n)).toMatchObject([{ code: 'nh_wartet', weiter: { adresse: '#/storage' } }])
	})

	it('führt bei Lücken zu dem Stand, in dem etwas fehlt', () => {
		const p = probleme(lage({ laeufe: [lauf({ ergebnis: { stand: 's7', vollstaendig: false } })] }), null)
		expect(p[0]).toMatchObject({ code: 'luecken', art: 'warning', weiter: { adresse: '#/backups/s7' } })
	})
})

describe('hinweise', () => {
	it('hat zu jedem Code des Kerns einen eigenen Satz', () => {
		const gefunden = new Set<string>()
		const kern = import.meta.glob<string>(['../../lib/Lauf/Luecken.php', '../../lib/Rueckholung/Dateien/Rueckhollauf.php'], { query: '?raw', import: 'default', eager: true })
		expect(Object.keys(kern)).toHaveLength(2)
		for (const text of Object.values(kern)) {
			for (const m of text.matchAll(/const \w+ = '([a-z]+_[a-z_]+|verweis|sonderdatei|bewegung)'/g)) {
				gefunden.add(m[1]!)
			}
		}
		expect(gefunden.size).toBeGreaterThan(12)
		const ohne = [...gefunden].filter((code) => hinweis({ code, zahl: 2, beispiele: [] }).text.startsWith('Note from the server'))
		expect(ohne).toEqual([])
	})

	it('trennt fehlende Daten von bloßen Auskünften', () => {
		expect(hinweis({ code: 'datei_unlesbar', zahl: 1, beispiele: ['a'] })).toMatchObject({ fehlt: true, text: '1 file could not be read and is missing.', beispiele: ['a'] })
		expect(hinweis({ code: 'ausgeschlossen_log', zahl: 1, beispiele: [] }).fehlt).toBe(false)
		expect(hinweis({ code: 'ganz_neu', zahl: 1, beispiele: [] })).toMatchObject({ text: 'Note from the server: ganz_neu', fehlt: false })
	})

	it('nennt den Zustand eines Stands ehrlich, das Schlimmste zuerst', () => {
		expect(standmangel(stand())).toBeNull()
		expect(standmangel(stand({ lesbar: false, vollstaendig: false }))).toMatchObject({ art: 'fehler', text: 'Cannot be read' })
		expect(standmangel(stand({ beschaedigt: true, vollstaendig: false }))).toMatchObject({ art: 'fehler', text: 'Damaged' })
		expect(standmangel(stand({ ungeklaert: true, vollstaendig: false }))).toMatchObject({ art: 'warnung', text: 'Not checked yet' })
		expect(standmangel(stand({ zukunft: true }))).toMatchObject({ art: 'warnung' })
		expect(standmangel(stand({ vollstaendig: false, luecken: 3 }))?.text).toBe('Incomplete, 3 gaps')
		expect(standmangel(stand({ vollstaendig: false }))?.text).toBe('Incomplete')
	})

	it('zeigt einen gewünschten Abbruch sofort', () => {
		expect(phase(lauf({ zustand: 'dateien' }))).toBe('Backing up files')
		expect(phase(lauf({ zustand: 'dateien', abbruch: true }))).toBe('Stopping…')
	})
})
