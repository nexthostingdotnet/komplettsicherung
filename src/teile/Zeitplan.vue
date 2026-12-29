<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="ks-formular" novalidate @submit.prevent="speichern">
		<NcCheckboxRadioSwitch v-model="w.zeitplan_an" type="switch">
			{{ t('komplettsicherung', 'Back up every day') }}
		</NcCheckboxRadioSwitch>
		<div v-if="w.zeitplan_an" class="ks-zeit">
			<NcInputField v-model="w.uhrzeit"
				type="time"
				required
				:label="t('komplettsicherung', 'Start at')"
				:error="w.uhrzeit === ''"
				:helper-text="t('komplettsicherung', 'Time zone: {zone}', { zone: konfig.zeitzone })" />
		</div>

		<fieldset class="ks-behalten" :disabled="w.nur_anhaengen">
			<legend>{{ t('komplettsicherung', 'How long backups are kept') }}</legend>
			<p class="ks-leise">
				{{ t('komplettsicherung', 'At first one backup per day is kept, later one per week and then one per month. The 3 newest complete backups are always kept. Each one is a full state of your Nextcloud, but only changes take up space.') }}
			</p>
			<div class="ks-behalten__felder">
				<NcTextField v-for="f in felder"
					:key="f.name"
					v-model="w[f.name]"
					type="number"
					:min="f.min"
					:max="f.max"
					:disabled="w.nur_anhaengen"
					:label="f.titel" />
			</div>
		</fieldset>

		<NcCheckboxRadioSwitch v-model="w.nur_anhaengen"
			type="switch"
			:description="t('komplettsicherung', 'For storage that does not allow deleting. Old backups are kept forever, and the space used keeps growing.')">
			{{ t('komplettsicherung', 'Never delete anything') }}
		</NcCheckboxRadioSwitch>

		<div aria-live="polite">
			<p v-if="senkt" class="ks-leise">
				{{ t('komplettsicherung', 'These settings protect your backups less than before. Saving asks for your password, and all administrators are notified.') }}
			</p>
		</div>
		<Fehlerkasten :fehler="fehler" />
		<div class="ks-knoepfe">
			<NcButton type="submit" variant="primary" :disabled="laeuft || w.uhrzeit === ''">
				<template v-if="laeuft" #icon>
					<NcLoadingIcon />
				</template>
				{{ knopf }}
			</NcButton>
			<slot />
			<span role="status">{{ gespeichert ? t('komplettsicherung', 'Saved') : '' }}</span>
		</div>
	</form>
</template>

<script setup lang="ts">
import type { Einstellungen, Konfig } from '../typen.ts'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Fehlerkasten from './Fehlerkasten.vue'
import { t } from '../l10n.ts'
import { einstellen, lager, nutzeAktion } from '../lager.ts'
import { schutzSinkt } from '../logik.ts'

const props = defineProps<{
	konfig: Konfig
	knopf: string
	/** läuft nach dem Speichern, noch unter demselben Knopf */
	danach?: () => Promise<unknown>
}>()

const { laeuft, fehler, tun } = nutzeAktion()
const gespeichert = ref(false)
const w = reactive(lesen(props.konfig))
// Grenzen wie in lib/Lauf/Konfig.php; der Server rückt andere Zahlen in diese Grenzen
const felder = [
	{ name: 'aufbewahren_tage', min: 1, max: 366, titel: t('komplettsicherung', 'One per day (days)') },
	{ name: 'aufbewahren_wochen', min: 0, max: 520, titel: t('komplettsicherung', 'One per week (weeks)') },
	{ name: 'aufbewahren_monate', min: 0, max: 240, titel: t('komplettsicherung', 'One per month (months)') },
] as const

const neu = computed<Einstellungen>(() => ({
	...w,
	aufbewahren_tage: Number(w.aufbewahren_tage),
	aufbewahren_wochen: Number(w.aufbewahren_wochen),
	aufbewahren_monate: Number(w.aufbewahren_monate),
}))
// Verglichen wird mit dem, was gilt; bei der Einrichtung weicht der Vorschlag davon ab
const senkt = computed(() => schutzSinkt(lager.lage?.konfig ?? props.konfig, neu.value))

watch(w, () => {
	gespeichert.value = false
})

function lesen(k: Konfig) {
	return {
		zeitplan_an: k.zeitplan_an,
		uhrzeit: k.uhrzeit,
		aufbewahren_tage: String(k.aufbewahren.tage),
		aufbewahren_wochen: String(k.aufbewahren.wochen),
		aufbewahren_monate: String(k.aufbewahren.monate),
		nur_anhaengen: k.nur_anhaengen,
	}
}

async function speichern(): Promise<void> {
	const gut = await tun(async () => {
		// Was der Server daraus gemacht hat
		Object.assign(w, lesen((await einstellen(neu.value)).konfig))
		await props.danach?.()
	})
	await nextTick()
	gespeichert.value = gut
}
</script>
