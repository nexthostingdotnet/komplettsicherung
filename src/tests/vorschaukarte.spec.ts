// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Ein beschädigter Stand ersetzt die Nextcloud nur, wenn der Admin ausdrücklich zustimmt, auch wenn der Schaden erst beim Absenden auffällt.
import type { Vorschau } from '../typen.ts'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, expect, it, vi } from 'vitest'
import { JETZT, lage } from './muster.ts'

const post = vi.hoisted(() => vi.fn())
vi.mock('../api.ts', async (echt) => ({
	...await echt<typeof import('../api.ts')>(),
	mitPasswort: (tun: (p: typeof post) => unknown) => tun(post),
}))

const { ApiFehler } = await import('../api.ts')
const { default: Vorschaukarte } = await import('../teile/Vorschaukarte.vue')

const vorschau = (beschaedigt: boolean): Vorschau => ({
	stand: 's1', zeit: JETZT, alter: 60, neuester: null, neuere_unlesbar: 0, sitzungen: 0, version: '35.0.3', server: '35.0.3', tabellen: 1, zeilen: 1, groesse: 1, platz_noetig: 1, platz_frei: 9, andere_datenbank: false, upgrade: false, genau: true, vollstaendig: true, beschaedigt, ungeklaert: false, ausgelassen: [], probleme: [],
})

/** Datum bestätigen und das Wort eintippen, wie es immer verlangt wird */
async function ausfuellen(beschaedigt: boolean) {
	const k = mount(Vorschaukarte, { props: { vorschau: vorschau(beschaedigt) } })
	const haken = k.findAll('input[type=checkbox]')
	await haken[haken.length - 1]!.setValue(true)
	await k.find('input[type=text]').setValue('RESTORE')
	return k
}

const gesperrt = (k: Awaited<ReturnType<typeof ausfuellen>>) => k.find('button[type=submit]').attributes('disabled') !== undefined

beforeEach(() => {
	post.mockReset()
})

it('verlangt bei einem heilen Stand keine weitere Zustimmung', async () => {
	post.mockResolvedValue({ lage: lage() })
	const k = await ausfuellen(false)
	expect(k.findAll('input[type=checkbox]')).toHaveLength(1)
	expect(gesperrt(k)).toBe(false)
	await k.find('form').trigger('submit')
	expect(post).toHaveBeenCalledWith('api/ganz/starten', { stand: 's1', abmelden: false, trotz_schaden: false })
})

it('sagt, dass ein ungeklärter Schaden erst geprüft wird, und verlangt dafür keine Zustimmung', () => {
	const k = mount(Vorschaukarte, { props: { vorschau: { ...vorschau(false), ungeklaert: true } } })
	expect(k.text()).toContain('Whether this backup is affected is checked first')
	expect(k.text()).not.toContain('This backup is damaged.')
	expect(k.findAll('input[type=checkbox]')).toHaveLength(1)
})

it('gibt einen beschädigten Stand erst nach eigener Zustimmung frei', async () => {
	post.mockResolvedValue({ lage: lage() })
	const k = await ausfuellen(true)
	expect(k.text()).toContain('This backup is damaged.')
	expect(gesperrt(k)).toBe(true)
	await k.findAll('input[type=checkbox]')[0]!.setValue(true)
	expect(gesperrt(k)).toBe(false)
	await k.find('form').trigger('submit')
	expect(post).toHaveBeenCalledWith('api/ganz/starten', { stand: 's1', abmelden: false, trotz_schaden: true })
})

it('fragt neu, wenn der Schaden erst beim Absenden bekannt wird', async () => {
	post.mockRejectedValue(new ApiFehler('rueckholung_stand_beschaedigt', 409, 'Data is missing'))
	const k = await ausfuellen(false)
	await k.find('form').trigger('submit')
	await flushPromises()
	expect(k.emitted('schaden')).toHaveLength(1)
	expect(k.text()).toContain('Data is missing')
	await k.setProps({ vorschau: vorschau(true) })
	expect(gesperrt(k)).toBe(true)
	expect(post).toHaveBeenCalledOnce()
})
