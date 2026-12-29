<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :open="true"
		:name="n('komplettsicherung', 'Restore %n item', 'Restore %n items', pfade.length)"
		size="normal"
		@update:open="$emit('zu')">
		<div class="ks-holen">
			<p>{{ t('komplettsicherung', 'From the backup of {date}.', { date: zeitpunkt(stand.zeit) }) }}</p>
			<ul class="ks-beispiele" translate="no">
				<li v-for="p in pfade.slice(0, 5)" :key="p">
					{{ titel(p) }}
				</li>
				<li v-if="pfade.length > 5">
					{{ n('komplettsicherung', 'and %n more', 'and %n more', pfade.length - 5) }}
				</li>
			</ul>
			<fieldset>
				<legend>{{ t('komplettsicherung', 'Where to?') }}</legend>
				<NcCheckboxRadioSwitch v-if="eigene(pfade)"
					v-model="wohin"
					type="radio"
					name="ks-wohin"
					value="neu"
					:description="t('komplettsicherung', 'Creates a folder “Restored …” in the files of the account they belong to. Nothing is overwritten.')">
					{{ t('komplettsicherung', 'New folder in the same account') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="wohin"
					type="radio"
					name="ks-wohin"
					value="mir"
					:description="t('komplettsicherung', 'Creates a folder “Restored …” in your own files. Nothing is overwritten.')">
					{{ t('komplettsicherung', 'New folder in my files') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-if="kannAnOrt(pfade)"
					v-model="wohin"
					type="radio"
					name="ks-wohin"
					value="ort"
					:description="t('komplettsicherung', 'Files with the same name are replaced by the version from the backup. Newer files with other names stay.')">
					{{ t('komplettsicherung', 'Original place') }}
				</NcCheckboxRadioSwitch>
			</fieldset>
			<NcCheckboxRadioSwitch v-if="wohin === 'ort'" v-model="sicher">
				{{ t('komplettsicherung', 'Yes, replace the current files') }}
			</NcCheckboxRadioSwitch>
			<Fehlerkasten :fehler="fehler" />
		</div>
		<template #actions>
			<NcButton :disabled="laeuft" @click="$emit('zu')">
				{{ t('komplettsicherung', 'Cancel') }}
			</NcButton>
			<NcButton :variant="wohin === 'ort' ? 'error' : 'primary'" :disabled="laeuft || (wohin === 'ort' && !sicher)" @click="los">
				<template v-if="laeuft" #icon>
					<NcLoadingIcon />
				</template>
				{{ t('komplettsicherung', 'Restore') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup lang="ts">
import type { Lage, Stand } from '../typen.ts'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import Fehlerkasten from './Fehlerkasten.vue'
import { mitPasswort } from '../api.ts'
import { zeitpunkt } from '../format.ts'
import { n, t } from '../l10n.ts'
import { nutzeAktion, uebernehmen } from '../lager.ts'
import { eigene, kannAnOrt, titel } from '../pfade.ts'

const props = defineProps<{ stand: Stand, pfade: string[] }>()
const emit = defineEmits<{ zu: [], begonnen: [] }>()

const { laeuft, fehler, tun } = nutzeAktion()
const wohin = ref<'neu' | 'mir' | 'ort'>(eigene(props.pfade) ? 'neu' : 'mir')
const sicher = ref(false)

async function los(): Promise<void> {
	const gut = await tun(() => mitPasswort(async (post) => uebernehmen(await post<{ lage: Lage }>('api/staende/holen', {
		stand: props.stand.id,
		pfade: props.pfade,
		wohin: wohin.value === 'ort' ? 'ort' : 'neu',
		nutzer: wohin.value === 'mir' ? document.head.dataset.user ?? '' : null,
	}))))
	if (gut) {
		emit('begonnen')
	}
}
</script>
