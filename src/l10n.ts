// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Übersetzen ohne HTML-Maskierung: Vue gibt alles als Text aus, sonst stünde „&amp;“ auf der Seite. Die Aufrufe lauten wie bei
// @nextcloud/l10n, damit ops/l10n.mjs sie findet.
import { translate, translatePlural } from '@nextcloud/l10n'

type Werte = Record<string, string | number>

const ROH = { escape: false, sanitize: false }

export function t(app: string, text: string, werte: Werte = {}): string {
	return translate(app, text, werte, undefined, ROH)
}

export function n(app: string, einzahl: string, mehrzahl: string, zahl: number, werte: Werte = {}): string {
	return translatePlural(app, einzahl, mehrzahl, zahl, werte, ROH)
}
