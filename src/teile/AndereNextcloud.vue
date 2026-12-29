<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section v-if="lage.fuehrung" class="ks-kasten" aria-labelledby="ks-andere-titel">
		<h4 id="ks-andere-titel">
			{{ fremdtitel(lage) }}
		</h4>
		<p>{{ lage.fuehrung.text }}</p>
		<NexthostingKnopf v-if="lage.fuehrung.getrennt" class="ks-knopfblock" />
		<div v-else class="ks-knoepfe">
			<NcButton variant="primary" :disabled="laeuft || beschaeftigt(lage)" @click="uebernehmen">
				<template v-if="laeuft" #icon>
					<NcLoadingIcon />
				</template>
				{{ t('komplettsicherung', 'Continue the backup here') }}
			</NcButton>
		</div>
		<Fehlerkasten :fehler="fehler" />
	</section>
</template>

<script setup lang="ts">
import type { Lage } from '../typen.ts'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import Fehlerkasten from './Fehlerkasten.vue'
import NexthostingKnopf from './NexthostingKnopf.vue'
import { weiterfuehrenFragen } from '../fuehrung.ts'
import { fremdtitel } from '../hinweise.ts'
import { t } from '../l10n.ts'
import { nutzeAktion } from '../lager.ts'
import { beschaeftigt } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()
const { laeuft, fehler, tun } = nutzeAktion()

function uebernehmen(): void {
	const f = props.lage.fuehrung
	if (f) {
		tun(() => weiterfuehrenFragen(f))
	}
}
</script>
