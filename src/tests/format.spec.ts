// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Der Tag im Vertrag ist überall derselbe, egal in welcher Zeitzone der Browser steht
import { describe, expect, it } from 'vitest'
import { vertragstag } from '../format.ts'

describe('vertragstag', () => {
	it('nennt den Tag nach deutscher Zeit', () => {
		expect(vertragstag(Date.parse('2099-01-31T23:30:00Z') / 1000)).toContain('February 1')
		expect(vertragstag(Date.parse('2099-06-30T22:00:00Z') / 1000)).toContain('July 1')
		expect(vertragstag(Date.parse('2099-06-30T21:59:00Z') / 1000)).toContain('June 30')
	})
})
