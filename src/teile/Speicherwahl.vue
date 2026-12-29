<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ks-wahl">
		<section class="ks-angebot" aria-labelledby="ks-angebot-titel">
			<h4 id="ks-angebot-titel" class="ks-angebot__titel">
				<img :src="imagePath('komplettsicherung', dunkel ? 'nexthosting-weiss.svg' : 'nexthosting.svg')"
					alt=""
					width="30"
					height="30">
				{{ t('komplettsicherung', 'Storage from Nexthosting') }}
			</h4>
			<p class="ks-angebot__satz">
				{{ t('komplettsicherung', 'Order it, agree once, and this Nextcloud is connected.') }}
			</p>
			<ul class="ks-angebot__liste">
				<li v-for="p in punkte" :key="p">
					<NcIconSvgWrapper :path="HAKEN" :size="20" />
					<span>{{ p }}</span>
				</li>
			</ul>
			<NexthostingKnopf />
		</section>

		<section aria-labelledby="ks-eigen-titel">
			<h4 id="ks-eigen-titel">
				{{ t('komplettsicherung', 'Your own storage') }}
			</h4>
			<p>{{ t('komplettsicherung', 'Free of charge, with every function and without limits. You can switch at any time.') }}</p>
			<p v-if="erste">
				{{ t('komplettsicherung', 'Do you already have a backup made with this app? Choose the storage it is in. You can then open it and restore from it.') }}
			</p>
			<Fehlerkasten :fehler="artenFehler" />
			<NcLoadingIcon v-if="arten === null && !artenFehler" :size="32" :name="t('komplettsicherung', 'Loading…')" />
			<ul v-else class="ks-arten">
				<li v-for="a in arten ?? []" :key="a.art">
					<button type="button" :disabled="!a.verfuegbar" @click="$emit('art', a)">
						<span class="ks-arten__name">{{ a.titel }}</span>
						<span class="ks-arten__text">{{ a.verfuegbar ? a.beschreibung : a.grund }}</span>
						<NcIconSvgWrapper v-if="a.verfuegbar"
							class="ks-arten__pfeil"
							:path="WEITER"
							:size="20"
							directional />
					</button>
				</li>
			</ul>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { ApiFehler } from '../api.ts'
import type { Art } from '../typen.ts'
import { imagePath } from '@nextcloud/router'
import { onMounted, ref } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { useIsDarkTheme } from '@nextcloud/vue/composables/useIsDarkTheme'
import Fehlerkasten from './Fehlerkasten.vue'
import NexthostingKnopf from './NexthostingKnopf.vue'
import { api, fehlerAus } from '../api.ts'
import { prozent } from '../format.ts'
import { HAKEN, WEITER } from '../icons.ts'
import { t } from '../l10n.ts'

defineProps<{ erste?: boolean }>()
defineEmits<{ art: [art: Art] }>()

const arten = ref<Art[] | null>(null)
const artenFehler = ref<ApiFehler | null>(null)
const dunkel = useIsDarkTheme()

/** Dauerhaft auf jedes Paket. Eingestellt wird der Satz im Shop; ändert er sich dort, muss er auch hier geändert werden. */
const NACHLASS_PROZENT = 10

// Nur Zusagen aus Plan Abschnitt 8
const punkte = [
	t('komplettsicherung', '{percent} off every storage plan for users of this app', { percent: prozent(NACHLASS_PROZENT) }),
	t('komplettsicherung', 'Servers in Germany'),
	t('komplettsicherung', 'Everything is encrypted on this server before it is sent. Nexthosting cannot read any of it.'),
	t('komplettsicherung', 'No access data to look up or type in'),
	t('komplettsicherung', 'Deleted backups can be recovered for 7 days'),
	t('komplettsicherung', 'Data processing agreement under the GDPR included'),
	t('komplettsicherung', 'Nexthosting runs, updates and monitors the storage'),
	t('komplettsicherung', 'Can be cancelled every month'),
]

onMounted(async () => {
	try {
		arten.value = (await api<{ arten: Art[] }>('get', 'api/speicher/arten')).arten
	} catch (e) {
		artenFehler.value = fehlerAus(e)
	}
})
</script>
