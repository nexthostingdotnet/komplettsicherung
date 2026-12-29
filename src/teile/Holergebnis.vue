<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard v-if="lauf.zustand !== 'abgebrochen'" :type="art" class="ks-holergebnis">
		<p>{{ satz }}</p>
		<ul v-if="hinweise.length > 0" class="ks-punkte ks-punkte--saetze">
			<li v-for="h in hinweise" :key="h.code">
				{{ h.text }} {{ h.rat }}
			</li>
		</ul>
		<p v-if="ordner !== null">
			<a :href="generateUrl('/apps/files/?dir=/{ordner}', { ordner })">{{ t('komplettsicherung', 'Open the folder') }}</a>
		</p>
	</NcNoteCard>
</template>

<script setup lang="ts">
import type { Hinweis, Lauf } from '../typen.ts'
import { generateUrl } from '@nextcloud/router'
import { computed } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { dateien, groesse, wann } from '../format.ts'
import { hinweis } from '../hinweise.ts'
import { t } from '../l10n.ts'

const props = defineProps<{ lauf: Lauf, jetzt: number }>()

const hinweise = computed(() => (props.lauf.ergebnis.hinweise ?? []).filter((h): h is Hinweis => typeof h !== 'string').map(hinweis))
const orte = computed(() => Object.entries(props.lauf.ergebnis.ordner ?? {}))
/** Der eigene Ordner lässt sich gleich öffnen */
const ordner = computed(() => orte.value.find(([uid]) => uid === document.head.dataset.user)?.[1] ?? null)
const art = computed(() => props.lauf.zustand === 'fehler' ? 'error' : (hinweise.value.some((h) => h.fehlt) ? 'warning' : 'success'))

const satz = computed(() => {
	const when = wann(props.lauf.beendet ?? 0, props.jetzt)
	if (props.lauf.zustand === 'fehler') {
		return t('komplettsicherung', 'The restore of files, {when}, failed: {reason}', { when, reason: props.lauf.fehler_text ?? '' })
	}
	const z = props.lauf.ergebnis.zaehler
	const was = { when, files: dateien(z?.dateien ?? 0), size: groesse(z?.bytes ?? 0) }
	if (props.lauf.ergebnis.wohin === 'ort') {
		return t('komplettsicherung', 'Restored to the original place {when}: {files}, {size}.', was)
	}
	return orte.value.length === 1
		? t('komplettsicherung', 'Restored {when}: {files}, {size}. You will find everything in the folder “{folder}” of {account}.', { ...was, folder: orte.value[0]![1], account: orte.value[0]![0] })
		: t('komplettsicherung', 'Restored {when}: {files}, {size}. You will find everything in a new folder “Restored …” of each account.', was)
})
</script>
