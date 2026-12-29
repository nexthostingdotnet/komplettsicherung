<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcNoteCard v-if="meldung" :type="meldung.art" :role="meldung.art === 'error' ? 'alert' : 'status'">
			<p>{{ meldung.text }}</p>
			<Pruefschritte v-if="meldung.schritte.some((s) => s.ergebnis === 'fehler')" :schritte="meldung.schritte" />
			<p v-if="meldung.technik" class="ks-leise">
				{{ t('komplettsicherung', 'Code for support: {code}', { code: meldung.technik }) }}
			</p>
		</NcNoteCard>

		<section v-if="nh?.wartet" class="ks-kasten" aria-labelledby="ks-konto-titel">
			<h4 id="ks-konto-titel">
				{{ nh.wartet.konto && nh.wartet.gruende.some((g) => g.code === 'konto')
					? t('komplettsicherung', 'Is this your customer account at Nexthosting?')
					: t('komplettsicherung', 'Use this storage?') }}
			</h4>
			<p v-if="nh.wartet.konto" class="ks-konto" translate="no">
				{{ nh.wartet.konto }}
			</p>
			<p v-for="g in gruende" :key="g.code" class="ks-absatz">
				{{ g.text }}
			</p>
			<p v-if="auch" class="ks-absatz">
				{{ lager.lage?.fuehrung?.folgen }}
			</p>
			<p v-else-if="!nh.wartet.neuer_bereich" class="ks-absatz">
				{{ t('komplettsicherung', 'There is already a backup in this storage. You can open it in the next step with its recovery key.') }}
			</p>
			<Pruefschritte v-if="nh.wartet.schritte.some((s) => s.ergebnis === 'fehler')" :schritte="nh.wartet.schritte" />
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton variant="primary" :disabled="laeuft" @click="ja">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ auch ? t('komplettsicherung', 'Yes, continue the backup here') : t('komplettsicherung', 'Yes, use this storage') }}
				</NcButton>
				<NcButton :disabled="laeuft" @click="nein">
					{{ t('komplettsicherung', 'No, do not use it') }}
				</NcButton>
			</div>
		</section>

		<section v-else-if="nh?.unterwegs" class="ks-kasten" aria-labelledby="ks-unterwegs-titel">
			<h4 id="ks-unterwegs-titel">
				{{ t('komplettsicherung', 'Not finished at Nexthosting yet') }}
			</h4>
			<p>{{ t('komplettsicherung', 'You started connecting {when}. If the storage is not paid or ready yet, come back later. This Nextcloud remembers where you were.', { when: wann(nh.unterwegs.seit, jetzt) }) }}</p>
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton v-if="nh.unterwegs.nochmal_ab !== null"
					variant="primary"
					:disabled="laeuft || jetzt < nh.unterwegs.nochmal_ab"
					@click="nochmal">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ t('komplettsicherung', 'Try again') }}
				</NcButton>
				<NcButton :variant="nh.unterwegs.nochmal_ab === null ? 'primary' : 'secondary'" :href="nh.unterwegs.adresse" target="_self">
					{{ t('komplettsicherung', 'Continue at Nexthosting') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="laeuft" @click="abbrechen">
					{{ t('komplettsicherung', 'Choose something else') }}
				</NcButton>
			</div>
		</section>
		<Fehlerkasten v-else :fehler="fehler" />
	</div>
</template>

<script setup lang="ts">
import type { NhStand, Pruefschritt } from '../typen.ts'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import Fehlerkasten from './Fehlerkasten.vue'
import Pruefschritte from './Pruefschritte.vue'
import { api, mitPasswort } from '../api.ts'
import { wann } from '../format.ts'
import { nachVerbindenWeiterfuehren } from '../fuehrung.ts'
import { t } from '../l10n.ts'
import { uebernimmt } from '../logik.ts'
import { lager, laden, nhUebernehmen, nutzeAktion, rueckkehr } from '../lager.ts'

const { laeuft, fehler, tun } = nutzeAktion()
const nh = computed(() => lager.nh)
/** Nach dem Konto fragt schon die Überschrift */
const gruende = computed(() => (nh.value?.wartet?.gruende ?? []).filter((g) => g.code !== 'konto' || !nh.value?.wartet?.konto))
/** Eine andere Nextcloud führt diese Sicherung: Mit dem Konto wird auch die Übernahme bestätigt, nicht erst danach noch einmal */
const auch = computed(() => uebernimmt(lager.lage, nh.value))
const jetzt = ref(Date.now() / 1000)
let uhr: ReturnType<typeof setInterval> | undefined

onMounted(() => {
	uhr = setInterval(() => {
		jetzt.value = Date.now() / 1000
	}, 5000)
})
onBeforeUnmount(() => {
	clearInterval(uhr)
	// Einmal gezeigt ist genug; sonst stünde „Verbunden“ bei jedem Besuch der Seite
	rueckkehr.value = ''
})

interface Meldung { art: 'success' | 'warning' | 'error', text: string, schritte: Pruefschritt[], technik: string }

/** Ergebnis des letzten Versuchs. Erfolge nur direkt nach der Rückkehr, Fehler, bis es geklappt hat oder ein Tag vorbei ist. */
const meldung = computed<Meldung | null>(() => {
	const s = nh.value
	if (rueckkehr.value === 'unbekannt') {
		return { art: 'error', text: s?.texte.unbekannt ?? '', schritte: [], technik: '' }
	}
	const e = s?.ergebnis
	if (!s || !e || e.code === 'bestaetigen') {
		return null
	}
	const gut = ['verbunden', 'erneuert', 'abgemeldet', 'abgemeldet_beendet'].includes(e.code)
	if (gut ? rueckkehr.value === '' : (s.zustand === 'verbunden' || jetzt.value - e.zeit > 86400)) {
		return null
	}
	return { art: gut ? 'success' : (['nur_hier_getrennt', 'nur_hier_beendet'].includes(e.code) ? 'warning' : 'error'), text: e.text, schritte: e.schritte, technik: gut ? '' : e.technik }
})

async function rufen(pfad: string, daten: Record<string, unknown> = {}): Promise<void> {
	nhUebernehmen(await api<{ stand: NhStand }>('post', 'nexthosting/' + pfad, daten))
	await laden()
}

/** Bestätigt wird genau das, was auf dem Bildschirm steht; hat sich etwas geändert, fragt der Server noch einmal. */
function ja(): Promise<boolean> {
	const w = nh.value?.wartet
	return tun(async () => {
		if (!w) {
			return
		}
		if (w.passwort || w.ersetzt_ziel || auch.value) {
			// Vor dem Verbinden festhalten: Danach fragt die Seite nach, und die Zustimmung galt dem, der jetzt dasteht
			const f = auch.value ? lager.lage?.fuehrung : null
			await mitPasswort(async (post) => {
				nhUebernehmen(await post<{ stand: NhStand }>('nexthosting/uebernehmen', { id: w.id, ziel_ersetzen: w.ersetzt_ziel }))
				if (f) {
					await nachVerbindenWeiterfuehren(post, f)
				}
			}).finally(laden)
		} else {
			await rufen('bestaetigen', { id: w.id })
		}
	})
}

function nein(): Promise<boolean> {
	return tun(() => rufen('verwerfen'))
}

function abbrechen(): Promise<boolean> {
	return tun(() => rufen('abbrechen'))
}

function nochmal(): Promise<boolean> {
	return tun(async () => {
		await mitPasswort(async (post) => nhUebernehmen(await post<{ stand: NhStand }>('nexthosting/nochmal')))
		await laden()
	})
}
</script>
