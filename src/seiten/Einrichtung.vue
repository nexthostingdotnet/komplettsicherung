<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ks-einrichtung">
		<h2>{{ lage.fertig ? t('komplettsicherung', 'Change the storage') : t('komplettsicherung', 'Set up Complete Backup') }}</h2>
		<p v-if="!lage.fertig" class="ks-vorspann">
			{{ t('komplettsicherung', 'Files, database, apps and settings of this Nextcloud, encrypted and ready to restore. This takes about 5 minutes.') }}
		</p>

		<NcStepper class="ks-stepper"
			:steps="schritte"
			:model-value="art ? 'verbinden' : jetzt"
			:aria-label="t('komplettsicherung', 'Setup')" />

		<h3 v-if="jetzt !== 'schluessel'" ref="kopf" tabindex="-1">
			{{ titel }}
		</h3>

		<template v-if="jetzt === 'speicher'">
			<Speicherformular v-if="art"
				:key="art.art"
				:art="art"
				:ziel="lage.ziel"
				@zurueck="art = null"
				@fertig="fertig" />
			<template v-else>
				<NexthostingSchritt />
				<Speicherwahl v-if="!lager.nh?.wartet && !lager.nh?.unterwegs" :erste="!lage.fertig" @art="waehlen" />
			</template>
		</template>

		<template v-else-if="jetzt === 'verbinden'">
			<NexthostingSchritt />
			<p>
				{{ t('komplettsicherung', 'Chosen storage: {name}', { name: speichername() }) }}
			</p>
			<SpeicherErkennen />
			<NcButton variant="tertiary" @click="andere = true">
				{{ t('komplettsicherung', 'Choose another storage') }}
			</NcButton>
		</template>

		<Schluesselschritt v-else-if="jetzt === 'schluessel'" />

		<template v-else>
			<section v-if="wahl" class="ks-kasten">
				<p>{{ t('komplettsicherung', 'The existing backup is open. Is this a new, empty Nextcloud that should be filled from it?') }}</p>
				<template v-if="lage.fuehrung">
					<p>{{ lage.fuehrung.ansehen }}</p>
					<p>{{ lage.fuehrung.folgen }}</p>
				</template>
				<Fehlerkasten :fehler="fehler" />
				<div class="ks-knoepfe">
					<NcButton variant="primary" :disabled="laeuft" @click="oeffnen('restore')">
						{{ t('komplettsicherung', 'Restore this Nextcloud') }}
					</NcButton>
					<NcButton v-if="!fuehrtHier(lage)" :disabled="laeuft" @click="oeffnen('backups')">
						{{ t('komplettsicherung', 'Only look and restore single files') }}
					</NcButton>
					<NcButton :disabled="laeuft" @click="fortfuehren">
						{{ fuehrtHier(lage) ? t('komplettsicherung', 'No, continue backing up') : t('komplettsicherung', 'Continue the backup here') }}
					</NcButton>
				</div>
			</section>
			<template v-else>
				<NcNoteCard v-if="cron !== 'gut'" type="warning">
					{{ cron === 'still'
						? t('komplettsicherung', 'The background jobs of Nextcloud are not running at the moment. Backups need them. Set up a cron job on the server that runs every 5 minutes.')
						: t('komplettsicherung', 'Nextcloud only does background work while someone uses it. For reliable backups, set up a cron job on the server.') }}
				</NcNoteCard>
				<Zeitplan :konfig="{ ...lage.konfig, zeitplan_an: true }" :knopf="t('komplettsicherung', 'Save and start the first backup')" :danach="los" />
			</template>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Art, Lage } from '../typen.ts'
import { computed, nextTick, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcStepper from '@nextcloud/vue/components/NcStepper'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import NexthostingSchritt from '../teile/NexthostingSchritt.vue'
import Schluesselschritt from '../teile/Schluesselschritt.vue'
import SpeicherErkennen from '../teile/SpeicherErkennen.vue'
import Speicherformular from '../teile/Speicherformular.vue'
import Speicherwahl from '../teile/Speicherwahl.vue'
import Zeitplan from '../teile/Zeitplan.vue'
import { gehe } from '../adresse.ts'
import { api, mitPasswort } from '../api.ts'
import { weiterfuehren } from '../fuehrung.ts'
import { t } from '../l10n.ts'
import { einstellen, geoeffnet, lager, nutzeAktion, speichername, uebernehmen } from '../lager.ts'
import { cronlage, fuehrtHier, schritt } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()

const { laeuft, fehler, tun } = nutzeAktion()
const art = ref<Art | null>(null)
const andere = ref(false)
const weitersichern = ref(false)
const kopf = ref<HTMLElement | null>(null)

const jetzt = computed(() => andere.value ? 'speicher' : schritt(props.lage, lager.nh))
/** Erst entscheiden, dann der Zeitplan. Führt eine andere die Sicherung, gilt das auch nach einem Neuladen der Seite. */
const wahl = computed(() => (geoeffnet.value && !weitersichern.value) || !fuehrtHier(props.lage))
const cron = computed(() => cronlage(props.lage))
const schritte = [
	{ id: 'speicher', label: t('komplettsicherung', 'Storage') },
	{ id: 'verbinden', label: t('komplettsicherung', 'Connect') },
	{ id: 'schluessel', label: t('komplettsicherung', 'Recovery key') },
	{ id: 'zeitplan', label: t('komplettsicherung', 'Schedule') },
]
const titel = computed(() => {
	switch (jetzt.value) {
	case 'speicher':
		if (lager.nh?.wartet || lager.nh?.unterwegs) {
			return t('komplettsicherung', 'Storage from Nexthosting')
		}
		return art.value ? t('komplettsicherung', 'Connect your storage') : t('komplettsicherung', 'Where should the backups go?')
	case 'verbinden': return t('komplettsicherung', 'Connect the storage')
	default: return wahl.value ? t('komplettsicherung', 'What do you want to do?') : t('komplettsicherung', 'When should backups run?')
	}
})

watch([jetzt, art], async () => {
	await nextTick()
	kopf.value?.focus()
	window.scrollTo?.({ top: 0 })
})
// Der Speicher von Nexthosting wurde gerade übernommen: weiter mit Schritt 2
watch(() => props.lage.ziel?.fingerabdruck + JSON.stringify(props.lage.ziel?.werte), () => {
	andere.value = false
})

function waehlen(a: Art): void {
	art.value = a
}

function fertig(): void {
	art.value = null
	andere.value = false
}

async function los(): Promise<void> {
	uebernehmen(await api('post', 'api/fertig'))
	uebernehmen(await api('post', 'api/sicherung/starten'))
	gehe('overview')
}

/** Ohne Zeitplan: Sonst käme die leere Nextcloud als neuester Stand in die Sicherung, die gerade gebraucht wird. */
function oeffnen(seite: 'restore' | 'backups'): Promise<boolean> {
	return tun(async () => {
		await einstellen({ zeitplan_an: false })
		uebernehmen(await api('post', 'api/fertig'))
		gehe(seite)
	})
}

function fortfuehren(): Promise<boolean> {
	const f = props.lage.fuehrung
	return tun(async () => {
		if (f) {
			await mitPasswort((post) => weiterfuehren(post, f))
		}
		weitersichern.value = true
	})
}
</script>
