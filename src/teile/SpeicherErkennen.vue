<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<p v-if="laeuft && !leer" role="status" class="ks-warten">
			<NcLoadingIcon />
			{{ t('komplettsicherung', 'Looking into the storage…') }}
		</p>
		<BestehendeSicherung v-if="fund" :fund="fund" />
		<div v-else-if="leer">
			<h4>{{ t('komplettsicherung', 'The storage is connected and empty') }}</h4>
			<p>{{ t('komplettsicherung', 'Everything is encrypted on this server before it is sent. For this, a recovery key is created now, which you save in the next step.') }}</p>
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton variant="primary" :disabled="laeuft" @click="anlegen">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ t('komplettsicherung', 'Create the recovery key') }}
				</NcButton>
			</div>
		</div>
		<template v-else-if="fehler">
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton variant="primary" :disabled="laeuft" @click="sehen">
					{{ t('komplettsicherung', 'Try again') }}
				</NcButton>
			</div>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Fund, Lage } from '../typen.ts'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import BestehendeSicherung from './BestehendeSicherung.vue'
import Fehlerkasten from './Fehlerkasten.vue'
import { api, mitPasswort } from '../api.ts'
import { t } from '../l10n.ts'
import { nutzeAktion, schluessel, uebernehmen } from '../lager.ts'

const { laeuft, fehler, tun } = nutzeAktion()
const fund = ref<Fund | null>(null)
const leer = ref(false)

onMounted(sehen)

function sehen(): Promise<boolean> {
	return tun(async () => {
		const a = await api<{ gefunden: Fund | null, leer: boolean, lage: Lage }>('post', 'api/speicher/erkennen')
		fund.value = a.gefunden
		leer.value = a.leer
		uebernehmen(a)
	})
}

function anlegen(): Promise<boolean> {
	return tun(async () => {
		const a = await mitPasswort((post) => post<{ schluessel: string, lage: Lage }>('api/speicher/anlegen'))
		schluessel.value = a.schluessel
		uebernehmen(a)
	})
}
</script>
