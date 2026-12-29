<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<template v-if="wechsel">
			<h3>{{ t('komplettsicherung', 'Change the storage') }}</h3>
			<Speicherformular v-if="art"
				:key="art.art"
				:art="art"
				:ziel="lage.ziel"
				@zurueck="zurueck"
				@fertig="fertig" />
			<template v-else>
				<NcButton variant="tertiary" @click="wechsel = false">
					<template #icon>
						<NcIconSvgWrapper :path="ZURUECK" :size="20" directional />
					</template>
					{{ t('komplettsicherung', 'Keep the current storage') }}
				</NcButton>
				<p>{{ t('komplettsicherung', 'Until the new storage has passed the test, backups continue to go to the current one.') }}</p>
				<Speicherwahl @art="art = $event" />
			</template>
		</template>

		<template v-else>
			<h3>{{ t('komplettsicherung', 'Storage') }}</h3>
			<NcNoteCard v-if="gewechselt" type="success">
				{{ t('komplettsicherung', 'The storage was tested and saved.') }}
			</NcNoteCard>
			<NexthostingSchritt />
			<AndereNextcloud v-if="lage.fuehrung && !nh?.wartet && !nh?.unterwegs" :lage="lage" />

			<NcNoteCard v-for="h in hinweise" :key="h.code" :type="h.art === 'fehler' ? 'error' : h.art === 'warnung' ? 'warning' : 'info'">
				<p>{{ h.text }}</p>
				<p v-if="h.adresse || h.code === 'schluessel_ungueltig'">
					<a v-if="h.adresse"
						:href="h.adresse"
						target="_blank"
						rel="noopener noreferrer">{{ verweis(h.code) }}</a>
					<NcButton v-else :disabled="laeuft" @click="erneuern">
						{{ t('komplettsicherung', 'Renew the access key') }}
					</NcButton>
				</p>
			</NcNoteCard>

			<dl class="ks-zeilen">
				<div>
					<dt>{{ t('komplettsicherung', 'Backups go to') }}</dt>
					<dd>
						<span>{{ speichername() }}</span>
						<span v-if="!aktiv && platzname" class="ks-lang" translate="no">{{ platzname }}</span>
					</dd>
				</div>
				<div v-if="aktiv && nh?.verbindung?.konto">
					<dt>{{ t('komplettsicherung', 'Customer account') }}</dt>
					<dd translate="no">
						{{ nh.verbindung.konto }}
					</dd>
				</div>
				<div>
					<dt>{{ t('komplettsicherung', 'Space used') }}</dt>
					<dd>
						<span>{{ belegung.text }}</span>
						<NcProgressBar v-if="belegung.anteil !== null"
							:value="belegung.anteil"
							:error="belegung.anteil >= 95"
							size="medium"
							:aria-label="t('komplettsicherung', 'Space used')" />
						<span v-if="belegung.stand" class="ks-leise">{{ belegung.stand }}</span>
					</dd>
				</div>
				<div v-if="aktiv && vertrag">
					<dt>{{ t('komplettsicherung', 'Contract') }}</dt>
					<dd>{{ vertrag }}</dd>
				</div>
			</dl>
			<div class="ks-knoepfe">
				<NcButton v-if="aktiv && adressen?.vergroessern && nh?.stand?.vertrag === 'aktiv'" :href="adressen.vergroessern" target="_blank">
					<template #icon>
						<NcIconSvgWrapper :path="EXTERN" :size="20" />
					</template>
					{{ t('komplettsicherung', 'Get more storage') }}
				</NcButton>
				<NcButton v-if="aktiv && nh?.zustand === 'verbunden'" :disabled="standAktion.laeuft.value" @click="aktualisieren">
					<template v-if="standAktion.laeuft.value" #icon>
						<NcLoadingIcon />
					</template>
					{{ t('komplettsicherung', 'Update the figures') }}
				</NcButton>
				<span role="status">{{ standText }}</span>
			</div>
			<Fehlerkasten :fehler="standAktion.fehler.value" />

			<h4>{{ t('komplettsicherung', 'Test the connection') }}</h4>
			<p>{{ t('komplettsicherung', 'Writes, reads and deletes a few small files in the storage.') }}</p>
			<div aria-live="polite">
				<NcNoteCard v-if="pruefung" :type="pruefung.gut ? 'success' : 'error'">
					<p>{{ pruefung.gut ? t('komplettsicherung', 'The storage works.') : t('komplettsicherung', 'The storage did not pass the test.') }}</p>
					<Pruefschritte :schritte="pruefung.schritte" />
				</NcNoteCard>
			</div>
			<div class="ks-knoepfe">
				<NcButton :disabled="pruefAktion.laeuft.value" @click="pruefen">
					<template v-if="pruefAktion.laeuft.value" #icon>
						<NcLoadingIcon />
					</template>
					{{ pruefAktion.laeuft.value ? t('komplettsicherung', 'Testing the storage…') : t('komplettsicherung', 'Test now') }}
				</NcButton>
			</div>
			<Fehlerkasten :fehler="pruefAktion.fehler.value" />

			<h4>{{ t('komplettsicherung', 'Change or disconnect') }}</h4>
			<p>
				{{ gesperrt
					? t('komplettsicherung', 'Not possible while a backup or restore is running.')
					: beendet
						? t('komplettsicherung', 'You can use another storage at any time. The backups at Nexthosting are not moved there.')
						: t('komplettsicherung', 'You can switch between your own storage and Nexthosting at any time. Backups in the old storage are kept.') }}
			</p>
			<div class="ks-knoepfe">
				<NcButton v-if="!aktiv" :disabled="gesperrt" @click="bearbeiten">
					{{ t('komplettsicherung', 'Edit access data') }}
				</NcButton>
				<NcButton :disabled="gesperrt" @click="wechsel = true">
					{{ t('komplettsicherung', 'Use another storage') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="gesperrt || laeuft" @click="trennen">
					{{ t('komplettsicherung', 'Disconnect') }}
				</NcButton>
			</div>
			<Fehlerkasten :fehler="fehler" />
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Art, Lage, NhStand, Pruefschritt } from '../typen.ts'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import AndereNextcloud from '../teile/AndereNextcloud.vue'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import NexthostingSchritt from '../teile/NexthostingSchritt.vue'
import Pruefschritte from '../teile/Pruefschritte.vue'
import Speicherformular from '../teile/Speicherformular.vue'
import Speicherwahl from '../teile/Speicherwahl.vue'
import { api, mitPasswort } from '../api.ts'
import { anteil, groesse, vertragstag, wann } from '../format.ts'
import { fragen } from '../frage.ts'
import { EXTERN, ZURUECK } from '../icons.ts'
import { t } from '../l10n.ts'
import { laden, lager, nhUebernehmen, nutzeAktion, speichername, uebernehmen } from '../lager.ts'
import { aufbewahrtBis, beschaeftigt, letzteSicherung, nhHinweise } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()

const { laeuft, fehler, tun } = nutzeAktion()
const standAktion = nutzeAktion()
const standText = ref('')
const pruefAktion = nutzeAktion()
const pruefung = ref<{ gut: boolean, schritte: Pruefschritt[] } | null>(null)
const wechsel = ref(false)
const gewechselt = ref(false)
const art = ref<Art | null>(null)

const nh = computed(() => lager.nh)
const aktiv = computed(() => nh.value?.verbindung?.ziel_aktiv === true)
const adressen = computed(() => nh.value?.stand?.adressen)
const gesperrt = computed(() => beschaeftigt(props.lage))
const beendet = computed(() => aktiv.value && nh.value?.stand?.vertrag === 'beendet')
const bis = computed(() => aufbewahrtBis(nh.value, props.lage.jetzt))
/** „Ziel nicht aktiv“ sagt die Zeile darüber schon, die Übernahme durch eine andere Nextcloud der Kasten */
const hinweise = computed(() => nhHinweise(nh.value).filter((h) => h.code !== 'ziel_nicht_aktiv' && !(h.code === 'getrennt' && props.lage.fuehrung?.getrennt)))

/** Wo der eigene Speicher liegt, ohne Zugangsdaten */
const platzname = computed(() => {
	const w = props.lage.ziel?.werte ?? {}
	return [w.pfad, w.endpunkt ?? w.adresse ?? w.server, w.bucket ?? w.freigabe, w.ordner].filter((x) => typeof x === 'string' && x !== '').join(' / ')
})

const belegung = computed<{ text: string, anteil: number | null, stand: string }>(() => {
	const s = nh.value?.stand
	if (aktiv.value && s && (s.speicher?.belegt ?? s.belegt) !== null) {
		const belegt = s.speicher?.belegt ?? s.belegt ?? 0
		const paket = s.speicher?.paket ?? null
		return {
			// Pakete sind in Schritten von 1000 verkauft: Wer 1 TB bestellt hat, soll hier nicht 931 GB lesen
			text: paket === null ? groesse(belegt, 1000) : t('komplettsicherung', '{used} of {total} used', { used: groesse(belegt, 1000), total: groesse(paket, 1000) }),
			anteil: paket === null ? null : anteil(belegt, paket),
			stand: t('komplettsicherung', 'As of {when}', { when: wann(s.abgerufen, props.lage.jetzt) }) + '.',
		}
	}
	const { belegt, gesamt, zeit } = props.lage.speicher
	if (typeof belegt !== 'number') {
		if (aktiv.value && nh.value?.zustand !== 'verbunden') {
			return { text: t('komplettsicherung', 'Not known'), anteil: null, stand: '' }
		}
		if (aktiv.value) {
			return { text: t('komplettsicherung', 'Not known yet. Select “Update the figures”.'), anteil: null, stand: '' }
		}
		return {
			text: letzteSicherung(props.lage) === null
				? t('komplettsicherung', 'Known after the first backup')
				: t('komplettsicherung', 'This storage does not tell how much space is used.'),
			anteil: null,
			stand: '',
		}
	}
	return {
		text: gesamt ? t('komplettsicherung', '{used} of {total} used', { used: groesse(belegt), total: groesse(gesamt) }) : groesse(belegt),
		anteil: gesamt ? anteil(belegt, gesamt) : null,
		stand: [
			zeit ? t('komplettsicherung', 'As of {when}', { when: wann(zeit, props.lage.jetzt) }) + '.' : '',
			gesamt ? t('komplettsicherung', 'This counts everything in the storage, not only backups.') : '',
		].filter((x) => x !== '').join(' '),
	}
})

const vertrag = computed(() => {
	const s = nh.value?.stand
	switch (s?.vertrag) {
	case 'gesperrt': return t('komplettsicherung', 'Locked')
	case 'beendet': return bis.value === null
		? t('komplettsicherung', 'Ended')
		: t('komplettsicherung', 'Ended, backups are kept until {date}', { date: vertragstag(bis.value) })
	case 'aktiv': return s.endet_am
		? t('komplettsicherung', 'Active until {date}', { date: vertragstag(s.endet_am) })
		: t('komplettsicherung', 'Active, can be cancelled every month')
	default: return ''
	}
})

async function pruefen(): Promise<void> {
	pruefung.value = null
	await pruefAktion.tun(async () => {
		pruefung.value = await api('post', 'api/speicher/pruefen')
	})
}

/** Wohin der Hinweis im Kundenbereich führt */
function verweis(code: string): string {
	switch (code) {
	case 'zahlung_offen':
	case 'gesperrt': return t('komplettsicherung', 'Go to the invoice')
	case 'platz': return t('komplettsicherung', 'Get more storage')
	case 'beendet': return t('komplettsicherung', 'Resume the storage')
	default: return t('komplettsicherung', 'Open the customer area')
	}
}

function aktualisieren(): Promise<boolean> {
	standText.value = ''
	return standAktion.tun(async () => {
		const vorher = nh.value?.stand?.abgerufen ?? 0
		nhUebernehmen(await api('post', 'nexthosting/stand'))
		if (nh.value?.zustand !== 'verbunden') {
			// Führt eine andere Nextcloud die Sicherung weiter, gehört jetzt deren Kasten hierher
			await laden()
		}
		const nachher = nh.value?.stand?.abgerufen ?? 0
		if (nachher > vorher) {
			standText.value = t('komplettsicherung', 'Updated')
		} else if (Date.now() / 1000 - nachher < 90) {
			// Der Server fragt höchstens einmal in der Minute
			standText.value = t('komplettsicherung', 'The figures are already up to date.')
		} else {
			standText.value = t('komplettsicherung', 'Nexthosting did not answer. Try again later. Backups are not affected by this.')
		}
	})
}

function erneuern(): Promise<boolean> {
	standText.value = ''
	return tun(async () => {
		await mitPasswort(async (post) => nhUebernehmen(await post<{ stand: NhStand }>('nexthosting/erneuern')))
		standText.value = nh.value?.ergebnis?.code === 'erneuert' ? nh.value.ergebnis.text : ''
	})
}

function bearbeiten(): Promise<boolean> {
	return tun(async () => {
		art.value = (await api<{ arten: Art[] }>('get', 'api/speicher/arten')).arten.find((a) => a.art === props.lage.ziel?.art) ?? null
		wechsel.value = true
	})
}

function zurueck(): void {
	wechsel.value = art.value?.art !== props.lage.ziel?.art
	art.value = null
}

function fertig(): void {
	wechsel.value = false
	art.value = null
	gewechselt.value = true
}

async function trennen(): Promise<void> {
	const text = [
		t('komplettsicherung', 'This Nextcloud forgets the storage, the keys and the history. No more backups are made.'),
	]
	if (!beendet.value) {
		text.push(t('komplettsicherung', 'The backups in the storage are kept. To open them again you need the recovery key or the backup password.'))
	} else if (bis.value !== null) {
		text.push(t('komplettsicherung', 'Your contract with Nexthosting has ended. The backups there are deleted on {date} if you do not resume the storage. After resuming it, you would have to connect again and need the recovery key or the backup password.', { date: vertragstag(bis.value) }))
	} else {
		text.push(t('komplettsicherung', 'Your contract with Nexthosting has ended.'))
	}
	if (aktiv.value && !beendet.value) {
		text.push(t('komplettsicherung', 'Your contract with Nexthosting continues. You can cancel it in the customer area.'))
	}
	if (await fragen(t('komplettsicherung', 'Disconnect the storage?'), text, t('komplettsicherung', 'Disconnect'), true)) {
		await tun(() => mitPasswort(async (post) => {
			if (nh.value?.verbindung) {
				nhUebernehmen(await post<{ stand: NhStand }>('nexthosting/trennen'))
			}
			uebernehmen(await post<{ lage: Lage }>('api/speicher/trennen'))
		}))
	}
}
</script>
