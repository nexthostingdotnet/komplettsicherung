<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="ks-formular" novalidate @submit.prevent="oeffnen">
		<h4>{{ t('komplettsicherung', 'There is already a backup here') }}</h4>
		<p>{{ t('komplettsicherung', 'It was started on {date}. Open it with its recovery key to continue it or to restore from it.', { date: datum(fund.angelegt) }) }}</p>

		<NcRadioGroup v-if="fund.passwort" v-model="womit" :label="t('komplettsicherung', 'Open with')">
			<NcRadioGroupButton value="schluessel" :label="t('komplettsicherung', 'Recovery key')" />
			<NcRadioGroupButton value="passwort" :label="t('komplettsicherung', 'Backup password')" />
		</NcRadioGroup>

		<NcPasswordField v-if="womit === 'passwort'"
			v-model="geheim"
			:label="t('komplettsicherung', 'Backup password')"
			:error="falsch"
			:helper-text="falsch ? t('komplettsicherung', 'This password does not open the backup.') : t('komplettsicherung', 'The password that was set for this backup, not the one of your account.')"
			autocomplete="off" />
		<NcTextField v-else
			v-model="geheim"
			class="ks-schluesselfeld"
			:label="t('komplettsicherung', 'Recovery key')"
			:error="falsch"
			:helper-text="falsch ? t('komplettsicherung', 'This key does not open the backup. Compare it group by group.') : t('komplettsicherung', '8 groups of 5 characters. Upper or lower case does not matter.')"
			autocomplete="off"
			spellcheck="false" />

		<Fehlerkasten v-if="!falsch" :fehler="fehler" />
		<p v-if="laedt" role="status">
			{{ t('komplettsicherung', 'The key is correct. Loading the list of backups. This can take a few minutes for large backups…') }}
		</p>
		<div class="ks-knoepfe">
			<NcButton type="submit" variant="primary" :disabled="laeuft || geheim.trim() === ''">
				<template v-if="laeuft" #icon>
					<NcLoadingIcon />
				</template>
				{{ t('komplettsicherung', 'Open this backup') }}
			</NcButton>
		</div>
		<p class="ks-leise">
			{{ t('komplettsicherung', 'Without the key or password nobody can open it. To start a new backup instead, use an empty folder or another storage.') }}
		</p>
	</form>
</template>

<script setup lang="ts">
import type { Fund, Lage } from '../typen.ts'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Fehlerkasten from './Fehlerkasten.vue'
import { api, mitPasswort } from '../api.ts'
import { datum } from '../format.ts'
import { t } from '../l10n.ts'
import { geoeffnet, nutzeAktion, uebernehmen } from '../lager.ts'

const props = defineProps<{
	fund: Fund
	/** neuer Speicher; ohne = der gespeicherte */
	art?: string
	werte?: Record<string, string | number | boolean>
}>()
const emit = defineEmits<{ fertig: [] }>()

const { laeuft, fehler, tun } = nutzeAktion()
const womit = ref('schluessel')
const geheim = ref('')
const laedt = ref(false)
/** Der Satz des Servers spricht immer vom Schlüssel */
const falsch = computed(() => fehler.value?.code === 'schluessel_falsch')

watch(womit, () => {
	geheim.value = ''
	fehler.value = null
})

async function oeffnen(): Promise<void> {
	const gut = await tun(async () => {
		const a = await mitPasswort((post) => post<{ lage: Lage }>('api/speicher/verbinden', {
			geheim: geheim.value,
			passwort: womit.value === 'passwort',
			...(props.art === undefined ? {} : { art: props.art, werte: props.werte }),
		}))
		laedt.value = true
		try {
			while (!(await api<{ fertig: boolean }>('post', 'api/speicher/laden')).fertig) {
				// je Aufruf bis zu 20 Sekunden, dann weiter
			}
		} finally {
			// Verbunden ist es auch, wenn das Verzeichnis noch nicht ganz da ist: Der nächste Lauf lädt den Rest
			laedt.value = false
			geheim.value = ''
			geoeffnet.value = true
			uebernehmen(a)
		}
	})
	if (gut) {
		emit('fertig')
	}
}
</script>
