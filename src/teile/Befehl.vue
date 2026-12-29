<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ks-befehl">
		<p>{{ text }}</p>
		<div class="ks-befehl__zeile">
			<code translate="no" tabindex="0">{{ befehl }}</code>
			<NcButton v-if="kannKopieren"
				variant="tertiary"
				:aria-label="t('komplettsicherung', 'Copy command')"
				@click="kopieren">
				<template #icon>
					<NcIconSvgWrapper :path="kopiert ? HAKEN : KOPIEREN" />
				</template>
			</NcButton>
		</div>
		<span class="hidden-visually" role="status">{{ kopiert ? t('komplettsicherung', 'Copied') : '' }}</span>
	</div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { HAKEN, KOPIEREN } from '../icons.ts'
import { t } from '../l10n.ts'

const props = defineProps<{ text: string, befehl: string }>()

const kannKopieren = window.isSecureContext && 'clipboard' in navigator
const kopiert = ref(false)

async function kopieren(): Promise<void> {
	try {
		await navigator.clipboard.writeText(props.befehl)
		kopiert.value = true
		setTimeout(() => {
			kopiert.value = false
		}, 3000)
	} catch {
		// Der Befehl steht daneben und lässt sich markieren
	}
}
</script>
