<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="ks-tage" aria-labelledby="ks-tage-titel">
		<h3 id="ks-tage-titel">
			{{ t('komplettsicherung', 'Last 14 days') }}
		</h3>
		<ol>
			<li v-for="d in reihe"
				:key="d.zeit"
				:class="'ks-tage__' + d.zustand"
				:title="d.name + ': ' + wort(d.zustand)">
				<span class="ks-tage__feld" aria-hidden="true">
					<NcIconSvgWrapper v-if="d.zustand !== 'nichts'" :path="BILD[d.zustand]" :size="16" />
				</span>
				<span class="ks-tage__tag" aria-hidden="true">{{ d.kurz }}</span>
				<span class="hidden-visually">{{ d.name }}: {{ wort(d.zustand) }}</span>
			</li>
		</ol>
		<p class="ks-leise">
			{{ satz }}
		</p>
	</section>
</template>

<script setup lang="ts">
import type { Tag, Tageszustand } from '../logik.ts'
import { getCanonicalLocale } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { datum } from '../format.ts'
import { HAKEN, KREUZ, STRICH } from '../icons.ts'
import { n, t } from '../l10n.ts'

const props = defineProps<{ tage: Tag[] }>()

const BILD: Record<Exclude<Tageszustand, 'nichts'>, string> = { gut: HAKEN, luecken: STRICH, fehler: KREUZ }

const reihe = computed(() => props.tage.map((d) => ({
	...d,
	name: datum(d.zeit),
	kurz: new Intl.DateTimeFormat(getCanonicalLocale(), { day: 'numeric' }).format(new Date(d.zeit * 1000)),
})))

const satz = computed(() => {
	const zahl = (z: Tageszustand) => props.tage.filter((d) => d.zustand === z).length
	return [
		n('komplettsicherung', 'Complete backup on %n day', 'Complete backup on %n days', zahl('gut')),
		zahl('luecken') > 0 ? n('komplettsicherung', 'incomplete on %n day', 'incomplete on %n days', zahl('luecken')) : '',
		zahl('fehler') > 0 ? n('komplettsicherung', 'failed on %n day', 'failed on %n days', zahl('fehler')) : '',
	].filter((x) => x !== '').join(', ') + '.'
})

function wort(z: Tageszustand): string {
	switch (z) {
	case 'gut': return t('komplettsicherung', 'complete backup')
	case 'luecken': return t('komplettsicherung', 'incomplete backup')
	case 'fehler': return t('komplettsicherung', 'backup failed')
	default: return t('komplettsicherung', 'no backup')
	}
}
</script>
