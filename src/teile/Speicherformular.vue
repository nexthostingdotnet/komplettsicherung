<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcButton variant="tertiary" :disabled="laeuft" @click="$emit('zurueck')">
			<template #icon>
				<NcIconSvgWrapper :path="ZURUECK" :size="20" directional />
			</template>
			{{ t('komplettsicherung', 'Other storage') }}
		</NcButton>

		<BestehendeSicherung v-if="fund"
			:fund="fund"
			:art="art.art"
			:werte="senden()"
			@fertig="$emit('fertig')" />

		<form v-else
			class="ks-formular"
			novalidate
			@submit.prevent="pruefen()">
			<h4>{{ art.titel }}</h4>
			<p>{{ art.beschreibung }}</p>

			<template v-for="f in sichtbar" :key="f.name">
				<div v-if="f.typ === 'host_schluessel'" class="ks-host">
					<p class="ks-host__titel">
						{{ f.titel }}
					</p>
					<p v-if="fingerabdruck" class="ks-host__abdruck" translate="no">
						{{ fingerabdruck }}
					</p>
					<NcNoteCard v-if="geaendert" type="warning">
						{{ t('komplettsicherung', 'The server shows a different key than before. Continue only if your provider confirms the change.') }}
					</NcNoteCard>
					<p :class="felder[f.name] ? 'ks-host__fehler' : 'ks-leise'">
						{{ felder[f.name] || f.hinweis }}
					</p>
					<NcButton :disabled="hostAktion.laeuft.value || !werte.server" @click="hostHolen">
						<template v-if="hostAktion.laeuft.value" #icon>
							<NcLoadingIcon />
						</template>
						{{ fingerabdruck ? t('komplettsicherung', 'Fetch the key again') : t('komplettsicherung', 'Fetch the key from the server') }}
					</NcButton>
					<Fehlerkasten :fehler="hostAktion.fehler.value" />
				</div>
				<Feldeingabe v-else
					:feld="f"
					:wert="werte[f.name] ?? f.vorgabe"
					:fehler="felder[f.name] ?? ''"
					:gesetzt="gesetzt[f.name] === true"
					:verfallen="verfallen"
					@update="setzen(f.name, $event)" />
			</template>

			<div aria-live="polite">
				<NcNoteCard v-if="schritte.length > 0" type="error">
					<p>{{ t('komplettsicherung', 'The storage did not pass the test. Nothing was changed.') }}</p>
					<Pruefschritte :schritte="schritte" />
				</NcNoteCard>
			</div>
			<Fehlerkasten :fehler="fehler" am-feld />

			<div class="ks-knoepfe">
				<NcButton type="submit" variant="primary" :disabled="laeuft">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ laeuft ? t('komplettsicherung', 'Testing the storage…') : t('komplettsicherung', 'Test and use this storage') }}
				</NcButton>
			</div>
			<p class="ks-leise">
				{{ t('komplettsicherung', 'The test writes, reads and deletes small files. With slow storage this can take a minute.') }}
			</p>
		</form>
	</div>
</template>

<script setup lang="ts">
import type { Art, Feld, Fund, Lage, Pruefschritt, Zielstand } from '../typen.ts'
import { computed, nextTick, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import BestehendeSicherung from './BestehendeSicherung.vue'
import Fehlerkasten from './Fehlerkasten.vue'
import Feldeingabe from './Feldeingabe.vue'
import Pruefschritte from './Pruefschritte.vue'
import { api, mitPasswort } from '../api.ts'
import { fragen } from '../frage.ts'
import { ZURUECK } from '../icons.ts'
import { t } from '../l10n.ts'
import { nutzeAktion, schluessel, uebernehmen } from '../lager.ts'
import { woandershin } from '../logik.ts'

const props = defineProps<{ art: Art, ziel: Zielstand | null }>()
const emit = defineEmits<{ zurueck: [], fertig: [] }>()

type Wert = string | number | boolean

const { laeuft, fehler, tun } = nutzeAktion()
const hostAktion = nutzeAktion()
// Dieselbe Art wie bisher: mit den gespeicherten Angaben beginnen, Geheimnisse kommen nie in den Browser
const bisher = props.ziel?.art === props.art.art ? props.ziel : null
const gesetzt = bisher?.gesetzt ?? {}
const werte = reactive<Record<string, Wert>>(Object.fromEntries(props.art.felder.map((f) => [f.name, bisher?.werte[f.name] ?? f.vorgabe])))
const fingerabdruck = ref(bisher?.fingerabdruck ?? '')
const geaendert = ref(false)
const felder = ref<Record<string, string>>({})
const schritte = ref<Pruefschritt[]>([])
const fund = ref<Fund | null>(null)

const verfallen = computed(() => bisher !== null && woandershin(props.art, bisher, werte))
const sichtbar = computed(() => props.art.felder.filter(gilt))

function gilt(f: Feld): boolean {
	return f.nur_wenn === null || werte[f.nur_wenn.feld] === f.nur_wenn.wert
}

function setzen(name: string, wert: Wert): void {
	werte[name] = wert
	delete felder.value[name]
	// Der Fingerabdruck gehört zu genau diesem Server
	if ((name === 'server' || name === 'port') && 'host_schluessel' in werte) {
		werte.host_schluessel = ''
		fingerabdruck.value = ''
		geaendert.value = false
	}
}

function hostHolen(): Promise<boolean> {
	return hostAktion.tun(async () => {
		const { host } = await api<{ host: { fingerabdruck: string, schluessel: string, geaendert: boolean } }>('post', 'api/speicher/hostschluessel',
			{ server: String(werte.server), port: Number(werte.port), eigenes_netz: werte.eigenes_netz === true })
		werte.host_schluessel = host.schluessel
		fingerabdruck.value = host.fingerabdruck
		geaendert.value = host.geaendert
		delete felder.value.host_schluessel
	})
}

function senden(): Record<string, Wert> {
	return Object.fromEntries(sichtbar.value.map((f) => [f.name, werte[f.name] ?? f.vorgabe]))
}

interface Antwort { gut: boolean, schritte: Pruefschritt[], gefunden: Fund | null, leer: boolean, schluessel: string | null, lage: Lage }

async function pruefen(): Promise<void> {
	schritte.value = []
	felder.value = {}
	const gut = await tun(() => mitPasswort(async (post) => {
		let a = await post<Antwort>('api/speicher/einrichten', { art: props.art.art, werte: senden(), neu: false })
		if (a.leer) {
			const neu = await fragen(t('komplettsicherung', 'Start again in this storage?'),
				[t('komplettsicherung', 'This storage is empty. Your backups so far stay in the old storage, but new ones go to the new one, starting with a complete backup.'),
					t('komplettsicherung', 'You get a new recovery key. Keep the old one as long as you keep the old backups.')],
				t('komplettsicherung', 'Start again here'))
			if (!neu) {
				return
			}
			a = await post<Antwort>('api/speicher/einrichten', { art: props.art.art, werte: senden(), neu: true })
		}
		if (!a.gut) {
			schritte.value = a.schritte
			return
		}
		if (a.gefunden !== null) {
			fund.value = a.gefunden
			return
		}
		schluessel.value = a.schluessel ?? ''
		uebernehmen(a)
		emit('fertig')
	}))
	if (!gut && fehler.value) {
		felder.value = { ...fehler.value.felder }
		await nextTick()
		document.querySelector<HTMLElement>('.ks-formular [aria-invalid="true"], .ks-formular .input-field--error input')?.focus()
	}
}
</script>
