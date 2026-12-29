<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<StandInhalt v-if="gewaehlt"
		:key="gewaehlt.id"
		:stand="gewaehlt"
		:pfad="ort.pfad"
		:lage="lage" />
	<section v-else aria-labelledby="ks-staende-titel">
		<h3 id="ks-staende-titel">
			{{ t('komplettsicherung', 'Backups') }}
		</h3>
		<p v-if="ort.stand && staende !== null" role="status">
			{{ t('komplettsicherung', 'This backup no longer exists. Choose another one.') }}
		</p>
		<Fehlerkasten :fehler="fehler" />
		<p v-if="laeuft && staende === null" role="status" class="ks-warten">
			<NcLoadingIcon />
			{{ t('komplettsicherung', 'Loading the list from the storage…') }}
		</p>
		<div v-else-if="fehler" class="ks-knoepfe">
			<NcButton :disabled="laeuft" @click="holen">
				{{ t('komplettsicherung', 'Try again') }}
			</NcButton>
		</div>
		<NcEmptyContent v-else-if="staende?.length === 0"
			:name="t('komplettsicherung', 'No backups yet')"
			:description="t('komplettsicherung', 'As soon as the first backup is finished, you can look into it here and restore files.')">
			<template #icon>
				<NcIconSvgWrapper :path="SICHERUNG" :size="64" />
			</template>
		</NcEmptyContent>
		<template v-else-if="staende">
			<p>{{ t('komplettsicherung', 'Each backup is a full state of your Nextcloud. Open one to look for files and restore them.') }}</p>
			<p v-if="woher === 'fremd'" class="ks-absatz">
				{{ t('komplettsicherung', 'These backups were made by another Nextcloud, or by this one before it moved to this server.') }}
			</p>
			<!-- Betrifft fast jede Zeile: Die Erklärung steht deshalb davor, nicht unter einer langen Liste -->
			<NcNoteCard v-if="staende.some((s) => s.ungeklaert)" type="warning">
				<p>{{ ungeklaert() }}</p>
			</NcNoteCard>
			<ul class="ks-liste">
				<li v-for="s in staende" :key="s.id">
					<component :is="s.lesbar ? 'a' : 'div'" class="ks-liste__zeile" :href="s.lesbar ? adresse('backups', s.id) : undefined">
						<NcIconSvgWrapper :class="'ks-farbe--' + (standmangel(s)?.art ?? 'gut')" :path="bild(s)" :size="20" />
						<span class="ks-liste__haupt">
							<strong>{{ zeitpunkt(s.zeit) }}</strong>
							<span v-if="standmangel(s)" class="ks-liste__mangel">{{ standmangel(s)?.text }}</span>
							<span v-else class="hidden-visually">{{ t('komplettsicherung', 'complete backup') }}</span>
							<span v-if="woher === 'gemischt' && s.lesbar && s.fremd" class="ks-leise">{{ vonAnderem() }}</span>
						</span>
						<span v-if="s.lesbar" class="ks-liste__neben">{{ dateien(s.zaehler.dateien ?? 0) }}, {{ groesse(s.zaehler.bytes ?? 0) }}</span>
						<span v-if="s.lesbar" class="ks-liste__neben ks-liste__neben--spaet">{{ ausloeser(s.ausloeser) }}</span>
						<NcIconSvgWrapper v-if="s.lesbar"
							:path="WEITER"
							:size="20"
							directional />
					</component>
				</li>
			</ul>
			<p v-if="staende.some((s) => s.lesbar && s.beschaedigt)" class="ks-leise ks-absatz">
				{{ beschaedigt() }}
			</p>
			<p v-if="woher === 'gemischt'" class="ks-leise ks-absatz">
				{{ t('komplettsicherung', '“From another server” means: made by another Nextcloud, or by this one before it moved to this server.') }}
			</p>
			<p v-if="staende.some((s) => !s.lesbar)" class="ks-leise ks-absatz">
				{{ t('komplettsicherung', 'A backup that cannot be read is damaged or was changed in the storage. The app does not use it and does not delete it. You can restore from the other backups.') }}
			</p>
		</template>
	</section>
</template>

<script setup lang="ts">
import type { Lage, Stand } from '../typen.ts'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import StandInhalt from '../teile/StandInhalt.vue'
import { adresse, ort } from '../adresse.ts'
import { api } from '../api.ts'
import { dateien, groesse, zeitpunkt } from '../format.ts'
import { ausloeser, beschaedigt, standmangel, ungeklaert, vonAnderem } from '../hinweise.ts'
import { FEHLER, GUT, SICHERUNG, WARNUNG, WEITER } from '../icons.ts'
import { t } from '../l10n.ts'
import { nutzeAktion } from '../lager.ts'
import { herkunft } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()
const { laeuft, fehler, tun } = nutzeAktion()
const staende = ref<Stand[] | null>(null)
const gewaehlt = computed(() => staende.value?.find((s) => s.id === ort.value.stand && s.lesbar) ?? null)
const woher = computed(() => herkunft(staende.value ?? []))

onMounted(holen)
// Eine Sicherung ist fertig geworden: Liste neu holen
watch(() => props.lage.offen?.id ?? 0, holen)

function holen(): Promise<boolean> {
	return tun(async () => {
		staende.value = (await api<{ staende: Stand[] }>('get', 'api/staende')).staende.sort((a, b) => b.zeit - a.zeit)
	})
}

function bild(s: Stand): string {
	const m = standmangel(s)
	return m === null ? GUT : (m.art === 'fehler' ? FEHLER : WARNUNG)
}
</script>
