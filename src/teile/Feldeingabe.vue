<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcCheckboxRadioSwitch v-if="feld.typ === 'schalter'"
		type="switch"
		:model-value="wert === true"
		:description="fehler || feld.hinweis"
		@update:model-value="$emit('update', $event)">
		{{ feld.titel }}
	</NcCheckboxRadioSwitch>

	<NcSelect v-else-if="feld.typ === 'auswahl'"
		class="ks-feld__wahl"
		:input-label="feld.titel"
		:options="feld.optionen"
		label="titel"
		:model-value="feld.optionen.find((o) => o.wert === wert) ?? null"
		:clearable="false"
		:searchable="false"
		@update:model-value="$emit('update', $event?.wert ?? feld.vorgabe)" />

	<NcPasswordField v-else-if="feld.typ === 'geheim'"
		:label="beschriftung"
		:model-value="String(wert)"
		:helper-text="hilfe"
		:error="fehler !== ''"
		autocomplete="new-password"
		@update:model-value="$emit('update', $event)" />

	<NcTextArea v-else-if="feld.typ === 'geheim_mehrzeilig'"
		:label="beschriftung"
		:model-value="String(wert)"
		:helper-text="hilfe"
		:error="fehler !== ''"
		autocomplete="off"
		spellcheck="false"
		resize="vertical"
		@update:model-value="$emit('update', $event)" />

	<NcTextField v-else
		:label="beschriftung"
		:model-value="String(wert)"
		:type="feld.typ === 'adresse' ? 'url' : feld.typ === 'zahl' ? 'number' : 'text'"
		:helper-text="hilfe"
		:error="fehler !== ''"
		autocomplete="off"
		autocapitalize="none"
		spellcheck="false"
		@update:model-value="$emit('update', feld.typ === 'zahl' ? Number($event) : String($event))" />
</template>

<script setup lang="ts">
import type { Feld } from '../typen.ts'
import { computed } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { t } from '../l10n.ts'

const props = defineProps<{
	feld: Feld
	wert: string | number | boolean
	fehler: string
	/** ein Geheimnis ist schon gespeichert und bleibt, wenn das Feld leer ist */
	gesetzt: boolean
	/** das gespeicherte Geheimnis gilt für die jetzigen Angaben nicht: Server, Konto oder Host-Schlüssel sind andere */
	verfallen: boolean
}>()
defineEmits<{ update: [wert: string | number | boolean] }>()

const beschriftung = computed(() => props.feld.pflicht ? props.feld.titel : t('komplettsicherung', '{field} (optional)', { field: props.feld.titel }))
const gespeichert = computed(() => {
	if (!props.gesetzt || props.wert !== '') {
		return ''
	}
	return props.verfallen
		? t('komplettsicherung', 'Enter it again. The saved one is only sent to the server and account it was saved for.')
		: t('komplettsicherung', 'Saved. Leave it empty to keep it.')
})
const hilfe = computed(() => (props.fehler !== '' ? [(props.verfallen && gespeichert.value) || props.fehler] : [gespeichert.value, props.feld.hinweis])
	.filter((x) => x !== '').join(' '))
</script>
