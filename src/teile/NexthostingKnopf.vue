<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<Fehlerkasten :fehler="fehler" />
		<NcButton variant="primary"
			size="large"
			:disabled="laeuft"
			@click="verbinden">
			<template v-if="laeuft" #icon>
				<NcLoadingIcon />
			</template>
			{{ t('komplettsicherung', 'Connect with Nexthosting') }}
		</NcButton>
		<p class="ks-leise ks-gesendet">
			{{ gesendet }}
		</p>
	</div>
</template>

<script setup lang="ts">
import type { NhStand } from '../typen.ts'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import Fehlerkasten from './Fehlerkasten.vue'
import { api, mitPasswort } from '../api.ts'
import { groesse } from '../format.ts'
import { t } from '../l10n.ts'
import { nhUebernehmen, nutzeAktion } from '../lager.ts'

const { laeuft, fehler, tun } = nutzeAktion()
const bytes = ref(0)

const gesendet = computed(() => bytes.value > 0
	? t('komplettsicherung', 'Opens nexthosting.net. This Nextcloud then sends its address, name and language, the version of this app and the size of its files ({size}), so that you are offered the right amount of storage. Nothing is sent before you click.', { size: groesse(bytes.value) })
	: t('komplettsicherung', 'Opens nexthosting.net. This Nextcloud then sends its address, name and language and the version of this app. Nothing is sent before you click.'))

onMounted(() => {
	api<{ bytes: number }>('get', 'api/groesse').then((a) => {
		bytes.value = a.bytes
	}, () => undefined)
})

function verbinden(): Promise<boolean> {
	return tun(() => mitPasswort(async (post) => {
		const a = await post<{ adresse: string, stand: NhStand }>('nexthosting/starten', bytes.value > 0 ? { groesse_bytes: bytes.value } : {})
		nhUebernehmen(a)
		window.location.assign(a.adresse)
	}))
}
</script>
