// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Aufrufe des Servers: Fehlerkörper, Anmeldung, Wartungsmodus, Passwortabfrage. Und was das Lager daraus macht.
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { lage, nh } from './muster.ts'

const axiosMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))
const strengMock = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/axios', () => ({
	default: axiosMock,
	isAxiosError: (e: unknown) => typeof e === 'object' && e !== null && 'isAxiosError' in e,
}))
vi.mock('@nextcloud/password-confirmation', () => ({
	addPasswordConfirmationInterceptors: vi.fn(),
	PwdConfirmationMode: { Lax: 'lax', Strict: 'strict' },
	withStrictPasswordConfirmation: strengMock,
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => '/index.php' + p }))

const { api, ApiFehler, fehlerAus, istAbbruch, istWeg, mitPasswort } = await import('../api.ts')
const { einstellen, lager, laden, nutzeAktion, rueckkehr, rueckkehrLesen, uebernehmen } = await import('../lager.ts')

const { nachVerbindenWeiterfuehren, weiterfuehren } = await import('../fuehrung.ts')
const { beantworten, rueckfrage } = await import('../frage.ts')

const axiosFehler = (status: number, data: unknown = null) => ({ isAxiosError: true, response: status ? { status, data } : undefined })

beforeEach(() => {
	vi.clearAllMocks()
	Object.assign(lager, { lage: null, nh: null, fehler: null, wegSeit: null })
})

describe('api', () => {
	it('schickt GET als Query, POST und PUT als Körper und fragt nur auf Wunsch nach dem Passwort', async () => {
		axiosMock.get.mockResolvedValue({ data: { a: 1 } })
		axiosMock.put.mockResolvedValue({ data: {} })
		await expect(api('get', 'api/staende/ordner', { stand: 's', pfad: '' })).resolves.toEqual({ a: 1 })
		expect(axiosMock.get).toHaveBeenCalledWith('/index.php/apps/komplettsicherung/api/staende/ordner', { params: { stand: 's', pfad: '' } })
		await api('put', 'api/einstellungen', { zeitplan_an: false }, true)
		expect(axiosMock.put).toHaveBeenCalledWith('/index.php/apps/komplettsicherung/api/einstellungen', { zeitplan_an: false }, { confirmPassword: 'lax' })
	})

	it('fragt nur dann streng nach dem Passwort, wenn die Einstellungen weniger schützen', async () => {
		const kunde = { post: vi.fn().mockResolvedValue({ data: { lage: lage() } }) }
		strengMock.mockImplementation((tun: (k: unknown) => unknown) => tun(kunde))
		axiosMock.put.mockResolvedValue({ data: { lage: lage() } })
		lager.lage = lage()
		await einstellen({ aufbewahren_tage: 30 })
		expect(axiosMock.put).toHaveBeenCalledOnce()
		expect(strengMock).not.toHaveBeenCalled()
		await einstellen({ aufbewahren_tage: 1 })
		expect(axiosMock.put).toHaveBeenCalledOnce()
		expect(kunde.post).toHaveBeenCalledWith('/index.php/apps/komplettsicherung/api/einstellungen/senken', { aufbewahren_tage: 1 }, {})
	})

	it('übernimmt Satz, Felder und Wortlaut des Speichers aus dem Fehlerkörper', () => {
		const f = fehlerAus(axiosFehler(422, { fehler: 'felder', text: 'Check the marked fields.', felder: { pfad: 'No such folder' }, server: '550 denied' }))
		expect(f).toMatchObject({ code: 'felder', status: 422, message: 'Check the marked fields.', felder: { pfad: 'No such folder' }, server: '550 denied' })
	})

	it('hat für jeden Status ohne eigenen Körper einen Satz', () => {
		const faelle: [number, string][] = [[401, 'abgemeldet'], [412, 'abgemeldet'], [403, 'verboten'], [429, 'zu_oft'], [503, 'wartung'], [0, 'netz'], [502, 'netz'], [504, 'netz'], [500, 'server']]
		for (const [status, code] of faelle) {
			const f = fehlerAus(axiosFehler(status, '<html>'))
			expect(f.code).toBe(code)
			expect(f.message).not.toBe('')
			expect(istWeg(f)).toBe(code === 'netz' || code === 'wartung')
		}
		expect(fehlerAus(new TypeError('x')).code).toBe('browser')
	})

	it('führt streng geschützte Aufrufe mit dem bestätigten Zugang aus', async () => {
		const kunde = { post: vi.fn().mockResolvedValue({ data: { ok: true } }) }
		strengMock.mockImplementation((tun: (k: unknown) => unknown) => tun(kunde))
		await expect(mitPasswort((post) => post('api/ganz/zurueck'))).resolves.toEqual({ ok: true })
		expect(kunde.post).toHaveBeenCalledWith('/index.php/apps/komplettsicherung/api/ganz/zurueck', {}, {})
		expect(axiosMock.post).not.toHaveBeenCalled()
	})

	it('behandelt eine geschlossene Passwortabfrage als nichts geschehen', async () => {
		const zu = new Error('Password confirmation dialog was cancelled')
		strengMock.mockRejectedValue(zu)
		const a = nutzeAktion()
		await expect(a.tun(() => mitPasswort((post) => post('x')))).resolves.toBe(false)
		expect(a.fehler.value).toBeNull()
		expect(istAbbruch(fehlerAus(zu))).toBe(true)
	})
})

describe('weiterfuehren', () => {
	const fuehrung = (besitzstand: string) => ({ getrennt: false, text: '', ansehen: '', folgen: '', besitzstand })

	it('nennt dem Server den Besitzer, den der Admin gesehen hat, nicht den von jetzt', async () => {
		lager.lage = lage({ fuehrung: fuehrung('jetzt') })
		const post = vi.fn().mockResolvedValue({ lage: lage() })
		await weiterfuehren(post, fuehrung('gesehen'))
		expect(post).toHaveBeenCalledExactlyOnceWith('api/speicher/weiterfuehren', { besitzstand: 'gesehen' })
		expect(lager.lage?.fuehrung).toBeNull()
	})

	it('zeigt nach einem Wechsel des Besitzers den neuen und versucht es nicht von selbst noch einmal', async () => {
		lager.lage = lage({ fuehrung: fuehrung('alt') })
		axiosMock.get.mockResolvedValue({ data: { lage: lage({ fuehrung: fuehrung('neu') }) } })
		const post = vi.fn().mockRejectedValue(new ApiFehler('besitzer_geaendert', 409, 'Another server'))
		await expect(weiterfuehren(post, fuehrung('alt'))).rejects.toMatchObject({ code: 'besitzer_geaendert' })
		expect(post).toHaveBeenCalledOnce()
		expect(lager.lage?.fuehrung?.besitzstand).toBe('neu')
	})

	it.each([[true, 2], [false, 1]])('nennt nach dem Verbinden mit Nexthosting den, der wirklich führt, und fragt nach ihm (Ja: %s)', async (ja, aufrufe) => {
		const neu = { ...fuehrung('neu'), folgen: 'cloud.example stops.' }
		axiosMock.get.mockResolvedValue({ data: { lage: lage({ fuehrung: neu }) } })
		const post = vi.fn().mockRejectedValueOnce(new ApiFehler('besitzer_geaendert', 409, 'Another server')).mockResolvedValue({ lage: lage() })
		const fertig = nachVerbindenWeiterfuehren(post, fuehrung('alt'))
		await vi.waitFor(() => expect(rueckfrage.offen).toBe(true))
		expect(rueckfrage.text).toEqual(['cloud.example stops.'])
		expect(post).toHaveBeenCalledOnce()
		beantworten(ja)
		await fertig
		expect(post).toHaveBeenCalledTimes(aufrufe)
		expect(post).toHaveBeenLastCalledWith('api/speicher/weiterfuehren', { besitzstand: ja ? 'neu' : 'alt' })
	})
})

describe('lager', () => {
	it('behält die letzte Lage, wenn Nextcloud im Wartungsmodus ist, und merkt sich, seit wann', async () => {
		const l = lage()
		axiosMock.get.mockResolvedValueOnce({ data: { lage: l } })
		await laden()
		expect(lager.lage).toEqual(l)
		axiosMock.get.mockRejectedValue(axiosFehler(503))
		await laden()
		const seit = lager.wegSeit
		expect(seit).not.toBeNull()
		await laden()
		expect([lager.lage?.fertig, lager.fehler?.code, lager.wegSeit]).toEqual([true, 'wartung', seit])
		axiosMock.get.mockResolvedValue({ data: { lage: l } })
		await laden()
		expect([lager.fehler, lager.wegSeit]).toEqual([null, null])
	})

	it('übernimmt aus einem Fehler den neuen Stand der Verbindung', async () => {
		const a = nutzeAktion()
		const n = nh({ zustand: 'unterwegs' })
		await a.tun(() => Promise.reject(new ApiFehler('x', 409, 'Not yet', { stand: n })))
		expect(lager.nh).toEqual(n)
		expect(a.fehler.value?.message).toBe('Not yet')
	})

	it('beginnt keine zweite Aktion, solange die erste läuft', async () => {
		const a = nutzeAktion()
		let fertig = () => {}
		const erste = a.tun(() => new Promise<void>((resolve) => {
			fertig = resolve
		}))
		const zweite = vi.fn()
		await expect(a.tun(zweite)).resolves.toBe(false)
		expect(zweite).not.toHaveBeenCalled()
		fertig()
		await expect(erste).resolves.toBe(true)
		expect(a.laeuft.value).toBe(false)
	})

	it('fragt nach einem Wechsel des Speichers auch den Stand von Nexthosting neu', async () => {
		const l = lage()
		uebernehmen({ lage: l })
		axiosMock.get.mockClear()
		axiosMock.get.mockResolvedValue({ data: { stand: nh() } })
		uebernehmen({ lage: lage() })
		expect(axiosMock.get).not.toHaveBeenCalled()
		uebernehmen({ lage: lage({ ziel: { ...l.ziel!, werte: { pfad: '/anders' } } }) })
		expect(axiosMock.get).toHaveBeenCalledTimes(1)
		expect(axiosMock.get.mock.calls[0]?.[0]).toContain('nexthosting/stand')
	})

	it('liest die Rückkehr vom Shop einmal und räumt die Adresse auf', () => {
		window.history.replaceState(null, '', '/x?nexthosting=zurueck&y=1#/storage')
		rueckkehrLesen()
		expect(rueckkehr.value).toBe('zurueck')
		expect(window.location.search + window.location.hash).toBe('?y=1#/storage')
		window.history.replaceState(null, '', '/x?nexthosting=%3Cb%3E')
		rueckkehrLesen()
		expect(rueckkehr.value).toBe('unbekannt')
	})
})
