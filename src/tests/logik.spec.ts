// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Schlüsse aus der Lage: Schritt der Einrichtung, „Bin ich gesichert?“, Hintergrundaufgaben, 14 Tage, Befehle.
import { describe, expect, it } from 'vitest'
import type { Art, Zielstand } from '../typen.ts'
import { beschaeftigt, cronlage, gruppe, herkunft, letzteHolung, letzterFehler, letzteSicherung, neuesterStand, nhHinweise, occ, rettung, schritt, schutzSinkt, tage, uebernimmt, woandershin, zustand } from '../logik.ts'
import { JETZT, lage, lauf, nh, stand, STUNDE, TAG } from './muster.ts'

const FREMD = { getrennt: false, text: 'The server cloud.example makes the backups.', ansehen: '', folgen: 'It stops.', besitzstand: 'b1' }
const luecken = { stand: 's2', vollstaendig: false }

describe('nhHinweise', () => {
	const h = (code: string) => ({ code, art: 'fehler' as const, text: code + '.', adresse: 'https://x' })

	it('nennt die offene Rechnung zusammen mit der Sperre', () => {
		expect(nhHinweise(nh({ hinweise: [h('gesperrt'), h('zahlung_offen'), h('platz')] })).map((x) => x.text)).toEqual(['gesperrt. zahlung_offen.', 'platz.'])
		expect(nhHinweise(nh({ hinweise: [h('zahlung_offen')] }))).toHaveLength(1)
		expect(nhHinweise(null)).toEqual([])
	})
})

describe('schritt', () => {
	it('folgt allein aus dem Server und ist deshalb nach einem Abbruch derselbe', () => {
		expect(schritt(lage({ ziel: null, eingerichtet: false, passt: false, fertig: false }), null)).toBe('speicher')
		expect(schritt(lage({ eingerichtet: false, passt: false, fertig: false }), nh())).toBe('verbinden')
		expect(schritt(lage({ fragen: [2, 5], fertig: false }), null)).toBe('schluessel')
		expect(schritt(lage({ fertig: false }), null)).toBe('zeitplan')
		expect(schritt(lage(), null)).toBe('fertig')
	})

	it('verlangt nach einem Wechsel des Speichers das Verbinden, auch wenn schon alles fertig war', () => {
		expect(schritt(lage({ passt: false }), null)).toBe('verbinden')
	})

	it('zeigt ein wartendes Konto vor allem anderen', () => {
		const w = nh({ zustand: 'wartet', wartet: { id: 'x', konto: 'K', passwort: false, bereich: '', gruende: [], ersetzt_ziel: true, schritte: [], seit: 0, neuer_bereich: true } })
		expect(schritt(lage({ passt: false }), w)).toBe('speicher')
	})

	it('wirft niemanden aus der fertigen App, nur weil ein neuer Schlüssel noch nicht bestätigt ist', () => {
		expect(schritt(lage({ fragen: [1] }), null)).toBe('fertig')
	})
})

describe('schutzSinkt', () => {
	const k = { ...lage().konfig, nur_anhaengen: true }
	const gleich = { zeitplan_an: true, uhrzeit: '02:00', aufbewahren_tage: 7, aufbewahren_wochen: 4, aufbewahren_monate: 6, nur_anhaengen: true }

	it('erkennt jede Einstellung, die weniger schützt, und nur diese', () => {
		for (const weniger of [{ zeitplan_an: false }, { nur_anhaengen: false }, { aufbewahren_tage: 6 }, { aufbewahren_wochen: 0 }, { aufbewahren_monate: 5 }]) {
			expect(schutzSinkt(k, { ...gleich, ...weniger })).toBe(true)
			expect(schutzSinkt(k, weniger)).toBe(true)
		}
		expect(schutzSinkt(k, gleich)).toBe(false)
		expect(schutzSinkt(k, {})).toBe(false)
		expect(schutzSinkt(k, { ...gleich, uhrzeit: '05:00', aufbewahren_tage: 30 })).toBe(false)
		expect(schutzSinkt({ ...k, zeitplan_an: false, nur_anhaengen: false }, { zeitplan_an: false, nur_anhaengen: false })).toBe(false)
	})

	it('rechnet mit den Grenzen des Servers', () => {
		expect(schutzSinkt({ ...k, aufbewahren: { tage: 1, wochen: 0, monate: 0 } }, { aufbewahren_tage: 0, aufbewahren_wochen: -1 })).toBe(false)
	})
})

describe('woandershin', () => {
	const art = { bindung: ['server', 'port', 'host_schluessel'] } as Art
	const bisher = { werte: { server: 'nas', port: 22, host_schluessel: 'ssh-ed25519 A' } } as unknown as Zielstand

	it('lässt das gespeicherte Passwort nur für denselben Server gelten', () => {
		expect(woandershin(art, bisher, { server: 'nas ', port: 22, host_schluessel: 'ssh-ed25519 A', ordner: 'anders' })).toBe(false)
		expect(woandershin(art, bisher, { server: 'nas', port: 23, host_schluessel: 'ssh-ed25519 A' })).toBe(true)
		expect(woandershin(art, bisher, { server: 'nas', port: 22, host_schluessel: 'ssh-ed25519 B' })).toBe(true)
	})
})

describe('zustand', () => {
	it('ist nur gut mit einer vollständigen Sicherung aus den letzten zwei Tagen', () => {
		expect(zustand(lage())).toBe('gut')
		expect(zustand(lage({ letzte_gute: JETZT - 2 * TAG }))).toBe('gut')
		expect(zustand(lage({ letzte_gute: JETZT - 2 * TAG - 1 }))).toBe('alt')
		expect(zustand(lage({ laeufe: [], letzte_gute: 0 }))).toBe('nie')
		expect(zustand(lage({ letzte_gute: 0 })), 'jede vollständige ist beschädigt').toBe('alt')
	})

	it('ist nie gut, solange eine andere Nextcloud die Sicherung führt', () => {
		expect(zustand(lage({ fuehrung: FREMD }))).toBe('fremd')
		expect(zustand(lage({ fuehrung: { ...FREMD, getrennt: true } }))).toBe('fremd')
	})

	it('nennt Lücken, wenn danach keine vollständige Sicherung mehr kam', () => {
		expect(zustand(lage({ laeufe: [lauf({ ergebnis: luecken })], letzte_gute: JETZT - TAG }))).toBe('luecken')
		expect(zustand(lage({ laeufe: [lauf({ ergebnis: luecken, begonnen: JETZT - TAG, beendet: JETZT - TAG })] }))).toBe('gut')
		expect(zustand(lage({ laeufe: [lauf({ ergebnis: luecken })], letzte_gute: 0 }))).toBe('luecken')
	})

	it('bleibt bei einer gescheiterten Sicherung ehrlich: Die gute von gestern gilt noch', () => {
		expect(zustand(lage({ laeufe: [lauf({ zustand: 'fehler' })], letzte_gute: JETZT - TAG }))).toBe('gut')
	})

	it('unterscheidet abgeschaltet von ausgefallen', () => {
		const l = lage({ letzte_gute: JETZT - 5 * TAG })
		expect(zustand({ ...l, konfig: { ...l.konfig, zeitplan_an: false } })).toBe('aus')
	})

	it('zählt nach einem Wechsel des Speichers nicht, was im alten liegt', () => {
		const l = lage({ letzte_gute: 0, speicher_seit: JETZT - 60 })
		expect(letzteSicherung(l)).toBeNull()
		expect(zustand(l)).toBe('nie')
	})
})

describe('Übernahme', () => {
	const getrennt = lage({ fuehrung: { ...FREMD, getrennt: true } })
	const wartet = { id: 'x', konto: 'K', passwort: false, bereich: 'b', gruende: [], ersetzt_ziel: false, schritte: [], seit: 1, neuer_bereich: false }

	it('fragt Konto und Übernahme nur dann in einem, wenn es um dieselbe Sicherung geht', () => {
		expect(uebernimmt(getrennt, nh({ zustand: 'wartet', wartet }))).toBe(true)
		expect(uebernimmt(getrennt, nh({ zustand: 'wartet', wartet: { ...wartet, ersetzt_ziel: true } }))).toBe(false)
		expect(uebernimmt(getrennt, nh({ zustand: 'wartet', wartet: { ...wartet, neuer_bereich: true } }))).toBe(false)
		expect(uebernimmt(lage(), nh({ zustand: 'wartet', wartet }))).toBe(false)
	})
})

describe('Läufe', () => {
	it('nimmt den jüngsten, gleich in welcher Reihenfolge sie kommen', () => {
		const alt = lauf({ id: 1, beendet: JETZT - TAG })
		const neu = lauf({ id: 2 })
		expect(letzteSicherung(lage({ laeufe: [alt, neu] }))?.id).toBe(2)
		expect(letzteSicherung(lage({ laeufe: [neu, alt] }))?.id).toBe(2)
	})

	it('meldet einen Fehler nur, bis wieder eine Sicherung geklappt hat; ein Abbruch ist keiner', () => {
		const kaputt = lauf({ id: 3, zustand: 'fehler', beendet: JETZT - 60 })
		expect(letzterFehler(lage({ laeufe: [kaputt, lauf()] }))?.id).toBe(3)
		expect(letzterFehler(lage({ laeufe: [{ ...kaputt, beendet: JETZT - TAG }, lauf()] }))).toBeNull()
		expect(letzterFehler(lage({ laeufe: [lauf({ zustand: 'abgebrochen', beendet: JETZT }), kaputt] }))?.id).toBe(3)
	})

	it('hält Rückholungen und Sicherungen auseinander', () => {
		const l = lage({ laeufe: [lauf({ id: 9, aufgabe: 'holen', beendet: JETZT }), lauf()] })
		expect(letzteHolung(l)?.id).toBe(9)
		expect(letzteSicherung(l)?.id).toBe(1)
	})

	it('sperrt bei allem, was den Speicher braucht', () => {
		const l = lage()
		expect(beschaeftigt(l)).toBe(false)
		expect(beschaeftigt({ ...l, offen: lauf({ beendet: null }) })).toBe(true)
		for (const k of ['wartet', 'arbeitet', 'offen'] as const) {
			expect(beschaeftigt({ ...l, ganz: { ...l.ganz, [k]: true } })).toBe(true)
		}
	})
})

describe('cronlage', () => {
	it('kennt Cron, Ajax und Stillstand', () => {
		expect(cronlage(lage())).toBe('gut')
		expect(cronlage(lage({ cron: { modus: 'ajax', zuletzt: 0 } }))).toBe('besuch')
		expect(cronlage(lage({ cron: { modus: 'cron', zuletzt: JETZT - 2 * STUNDE } }))).toBe('still')
	})

	it('hält eine lange Sicherung nicht für Stillstand', () => {
		expect(cronlage(lage({ cron: { modus: 'cron', zuletzt: JETZT - 9 * STUNDE }, arbeitet: true }))).toBe('gut')
	})
})

describe('tage', () => {
	it('zeigt 14 Tage, ältester zuerst, je Tag das beste Ergebnis', () => {
		const t = tage(lage({
			laeufe: [
				lauf({ zustand: 'fehler' }),
				lauf({ ergebnis: luecken }),
				lauf({ beendet: JETZT - TAG, zustand: 'fehler' }),
				lauf({ beendet: JETZT - 2 * TAG }),
				lauf({ beendet: JETZT - 13 * TAG }),
				lauf({ beendet: JETZT - 14 * TAG }),
				lauf({ beendet: JETZT - 3 * TAG, zustand: 'abgebrochen' }),
				lauf({ beendet: JETZT - 4 * TAG, aufgabe: 'holen' }),
			],
		}))
		expect(t.map((x) => x.zustand)).toEqual(['gut', ...Array(10).fill('nichts'), 'gut', 'fehler', 'luecken'])
	})

	it('zählt über die Zeitumstellung hinweg jeden Tag genau einmal', () => {
		const jetzt = new Date(2026, 9, 27, 0, 30).getTime() / 1000
		const namen = tage(lage({ jetzt, laeufe: [] })).map((x) => new Date(x.zeit * 1000).getDate())
		expect(namen).toEqual([14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27])
	})
})

describe('neuesterStand', () => {
	it('übergeht unlesbare Stände und solche aus der Zukunft', () => {
		expect(neuesterStand([stand({ id: 'a', zeit: 5 }), stand({ id: 'b', zeit: 9 }), stand({ id: 'c', zeit: 20, lesbar: false }), stand({ id: 'd', zeit: 30, zukunft: true })])?.id).toBe('b')
		expect(neuesterStand([])).toBeNull()
	})

	it('zieht einen heilen dem neueren beschädigten vor, nimmt aber zur Not den beschädigten', () => {
		const kaputt = stand({ id: 'k', zeit: 9, beschaedigt: true })
		expect(neuesterStand([kaputt, stand({ id: 'h', zeit: 5 })])?.id).toBe('h')
		expect(neuesterStand([kaputt, stand({ id: 'l', zeit: 5, lesbar: false })])?.id).toBe('k')
	})
})

describe('herkunft', () => {
	it('unterscheidet Stände von hier, von einem anderen Server und gemischte; unlesbare sagen nichts', () => {
		const hier = stand()
		const fremd = stand({ fremd: true })
		expect([[], [hier], [fremd, fremd], [hier, fremd], [fremd, stand({ lesbar: false })]].map(herkunft)).toEqual(['hier', 'hier', 'fremd', 'gemischt', 'fremd'])
	})
})

describe('Eingaben und Befehle', () => {
	it('nimmt Gruppen so, wie Menschen sie abtippen', () => {
		expect(gruppe(' ab-c d1 ')).toBe('ABCD1')
	})

	it('setzt nur in Anführungszeichen, was sie braucht', () => {
		const b = lage().befehl
		expect(occ(b, 'komplettsicherung:liste')).toBe('sudo -u www-data php /var/www/nextcloud/occ komplettsicherung:liste')
		expect(occ({ ...b, wurzel: '/srv/Meine Cloud\'s/' }, 'x')).toBe('sudo -u www-data php \'/srv/Meine Cloud\'\\\'\'s/occ\' x')
	})

	it('nennt rettung.php den Ordner von Nextcloud, wenn sie ihn nicht selbst findet', () => {
		const b = lage().befehl
		expect(rettung(b, '--zurueck')).toBe('sudo -u www-data php /var/www/nextcloud/custom_apps/komplettsicherung/rettung.php --zurueck')
		expect(rettung({ ...b, rettung: '/srv/apps/komplettsicherung/rettung.php' }, '--zurueck')).toMatch(/--zurueck --nextcloud=\/var\/www\/nextcloud$/)
	})
})
