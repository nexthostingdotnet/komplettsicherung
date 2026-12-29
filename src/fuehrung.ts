// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// In eine Ablage sichert immer nur eine Nextcloud. Ansehen und zurückholen dürfen alle, die den Schlüssel haben; wer weiterführen will,
// übernimmt sie ausdrücklich, und die bisherige hört auf. Die Zustimmung gilt nur der, die dabei auf dem Bildschirm stand.
import type { StrengerRuf } from './api.ts'
import type { Fuehrung, Lage } from './typen.ts'
import { fehlerAus, mitPasswort } from './api.ts'
import { fragen } from './frage.ts'
import { t } from './l10n.ts'
import { laden, lager, uebernehmen } from './lager.ts'

/**
 * Ohne Rückfrage: nur dort, wo die Folgen schon auf dem Bildschirm stehen. $gesehen ist die Führung von dem Augenblick, in dem der Admin
 * zugestimmt hat, nicht die von jetzt. Führt inzwischen eine dritte, zeigt die Seite danach diese, und der Admin entscheidet neu.
 */
export async function weiterfuehren(post: StrengerRuf, gesehen: Fuehrung): Promise<void> {
	try {
		uebernehmen(await post<{ lage: Lage }>('api/speicher/weiterfuehren', { besitzstand: gesehen.besitzstand }))
	} catch (e) {
		const f = fehlerAus(e)
		if (f.code === 'besitzer_geaendert') {
			await laden()
		}
		throw f
	}
}

/** Wer führt sie, und was heißt es, sie zu übernehmen? */
function folgenZeigen(gesehen: Fuehrung): Promise<boolean> {
	return fragen(t('komplettsicherung', 'Should this server continue the backup?'), gesehen.folgen, t('komplettsicherung', 'Continue the backup here'))
}

/** Erst nach den Folgen fragen, dann übernehmen */
export async function weiterfuehrenFragen(gesehen: Fuehrung): Promise<void> {
	if (await folgenZeigen(gesehen)) {
		await mitPasswort((post) => weiterfuehren(post, gesehen))
	}
}

/**
 * Direkt nach dem Verbinden mit Nexthosting. Vorher kam dieser Server nicht an den Speicher und konnte nur „ein anderer Server“ sagen; wer
 * es ist, weiß er erst jetzt. Ist es nicht der, den er zuletzt kannte, nennt die Rückfrage ihn, und der Admin entscheidet noch einmal.
 */
export async function nachVerbindenWeiterfuehren(post: StrengerRuf, gesehen: Fuehrung): Promise<void> {
	try {
		await weiterfuehren(post, gesehen)
	} catch (e) {
		const jetzt = lager.lage?.fuehrung
		if (fehlerAus(e).code !== 'besitzer_geaendert' || !jetzt) {
			throw e
		}
		if (await folgenZeigen(jetzt)) {
			await weiterfuehren(post, jetzt)
		}
	}
}
