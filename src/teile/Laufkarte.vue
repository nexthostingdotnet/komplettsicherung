<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="ks-kasten ks-lauf" :aria-label="lauf.aufgabe === 'holen' ? t('komplettsicherung', 'Restore in progress') : t('komplettsicherung', 'Backup in progress')">
		<div class="ks-lauf__kopf">
			<div>
				<p class="ks-lauf__phase" role="status">
					{{ satz }}
				</p>
				<p class="ks-leise">
					{{ fuss }}
				</p>
			</div>
			<NcButton :disabled="laeuft || lauf.abbruch" @click="stoppen">
				{{ t('komplettsicherung', 'Stop') }}
			</NcButton>
		</div>
		<div class="ks-lauf__balken" :class="{ 'ks-lauf__balken--ruht': !arbeitet }" aria-hidden="true" />
		<dl v-if="z && !wartet && !lauf.abbruch && !(pausiert && !z.dateien)" class="ks-zahlen">
			<div v-if="lauf.aufgabe === 'sichern'">
				<dt>{{ t('komplettsicherung', 'Files checked') }}</dt><dd>{{ zahl(z.dateien ?? 0) }}</dd>
			</div>
			<div v-else>
				<dt>{{ t('komplettsicherung', 'Files restored') }}</dt><dd>{{ zahl(z.dateien ?? 0) }}</dd>
			</div>
			<div>
				<dt>{{ t('komplettsicherung', 'Size') }}</dt><dd>{{ groesse(z.bytes ?? 0) }}</dd>
			</div>
			<div v-if="lauf.aufgabe === 'sichern'">
				<dt>{{ t('komplettsicherung', 'Newly uploaded') }}</dt><dd>{{ groesse(lage.fortschritt?.neu_bytes ?? 0) }}</dd>
			</div>
		</dl>
		<Fehlerkasten :fehler="fehler" />
	</section>
</template>

<script setup lang="ts">
import type { Lage, Lauf } from '../typen.ts'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import Fehlerkasten from './Fehlerkasten.vue'
import { api } from '../api.ts'
import { groesse, wann, zahl } from '../format.ts'
import { fragen } from '../frage.ts'
import { phase } from '../hinweise.ts'
import { t } from '../l10n.ts'
import { nutzeAktion, uebernehmen } from '../lager.ts'

const props = defineProps<{ lage: Lage, lauf: Lauf }>()
const { laeuft, fehler, tun } = nutzeAktion()

const arbeitet = computed(() => props.lage.arbeitet)
const z = computed(() => props.lage.fortschritt?.zaehler)
/** Noch gar nichts getan: Cron holt den Lauf beim nächsten Mal ab */
const wartet = computed(() => !arbeitet.value && (props.lauf.zustand === 'vorbereiten' || (props.lauf.aufgabe === 'holen' && !z.value?.dateien)) && !props.lauf.abbruch && !props.lauf.fehler)

/** Ein Fehler, der vorbeigehen kann: Der Server versucht es später von selbst noch einmal */
const pausiert = computed(() => !arbeitet.value && !props.lauf.abbruch && !!props.lauf.fehler_text)

const satz = computed(() => {
	if (pausiert.value) {
		return props.lauf.aufgabe === 'holen' ? t('komplettsicherung', 'The restore is paused') : t('komplettsicherung', 'The backup is paused')
	}
	if (wartet.value) {
		return props.lauf.aufgabe === 'holen' ? t('komplettsicherung', 'The restore starts within the next 5 minutes') : t('komplettsicherung', 'The backup starts within the next 5 minutes')
	}
	return phase(props.lauf)
})

const fuss = computed(() => {
	if (props.lauf.abbruch) {
		return t('komplettsicherung', 'This can take up to 5 minutes.')
	}
	if (pausiert.value) {
		return props.lauf.naechster <= props.lage.jetzt
			? t('komplettsicherung', '{reason} The next attempt starts within the next 5 minutes.', { reason: props.lauf.fehler_text ?? '' })
			: t('komplettsicherung', '{reason} Next attempt {when}.', { reason: props.lauf.fehler_text ?? '', when: wann(props.lauf.naechster, props.lage.jetzt) })
	}
	if (wartet.value) {
		return t('komplettsicherung', 'Nextcloud does this in the background. You can close this page.')
	}
	return t('komplettsicherung', 'Started {when}. It continues in the background, even if you close this page.', { when: wann(props.lauf.begonnen, props.lage.jetzt) })
})

async function stoppen(): Promise<void> {
	const text = props.lauf.aufgabe === 'holen'
		? t('komplettsicherung', 'Files that were already restored stay where they are.')
		: t('komplettsicherung', 'This backup is not kept. What was already uploaded is used again next time. Earlier backups are not affected.')
	if (await fragen(props.lauf.aufgabe === 'holen' ? t('komplettsicherung', 'Stop the restore?') : t('komplettsicherung', 'Stop the backup?'), text, t('komplettsicherung', 'Stop'))) {
		await tun(async () => uebernehmen(await api('post', 'api/sicherung/abbrechen')))
	}
}
</script>
