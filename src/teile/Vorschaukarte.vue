<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ks-vorschau">
		<p class="ks-vorschau__frage">
			{{ t('komplettsicherung', 'This Nextcloud goes back to') }}
			<strong>{{ zeitpunkt(vorschau.zeit) }}</strong>
			<span class="ks-vorschau__alter">{{ t('komplettsicherung', '{duration} ago', { duration: dauer(vorschau.alter) }) }}</span>
		</p>
		<NcNoteCard v-if="vorschau.neuester && vorschau.neuester.zeit > vorschau.zeit" type="warning">
			{{ t('komplettsicherung', 'This is not the newest backup. The newest one is from {date} ({duration} ago).', { date: zeitpunkt(vorschau.neuester.zeit), duration: dauer(vorschau.neuester.alter) }) }}
		</NcNoteCard>
		<p v-else>
			{{ t('komplettsicherung', 'This is the newest backup that this server can find. Do you remember a newer one? Then do not restore yet and first check who has access to the storage.') }}
		</p>
		<NcNoteCard v-if="vorschau.neuere_unlesbar > 0" type="warning">
			{{ n('komplettsicherung', 'There is {count} newer backup that cannot be read.', 'There are {count} newer backups that cannot be read.', vorschau.neuere_unlesbar, { count: zahl(vorschau.neuere_unlesbar) }) }}
		</NcNoteCard>

		<NcNoteCard v-if="vorschau.probleme.length > 0" type="error" role="alert">
			<p>{{ t('komplettsicherung', 'The restore cannot start yet:') }}</p>
			<ul class="ks-punkte ks-punkte--saetze">
				<li v-for="p in vorschau.probleme" :key="p.code + p.text">
					{{ p.text }}
				</li>
			</ul>
		</NcNoteCard>
		<NcNoteCard v-if="vorschau.beschaedigt" type="error">
			<p>{{ t('komplettsicherung', 'This backup is damaged. Choose an undamaged one if there is one.') }}</p>
			<p>{{ beschaedigt() }}</p>
		</NcNoteCard>
		<NcNoteCard v-else-if="vorschau.ungeklaert" type="warning">
			<p>{{ t('komplettsicherung', 'Data in the storage is missing or damaged. Whether this backup is affected is checked first, before anything is changed. If it is, the restore stops and you decide again.') }}</p>
		</NcNoteCard>
		<NcNoteCard v-if="!vorschau.vollstaendig" type="warning">
			{{ t('komplettsicherung', 'This backup is not complete. What is missing in it will also be missing after the restore.') }}
			<a :href="adresse('backups', vorschau.stand)">{{ t('komplettsicherung', 'See what is missing') }}</a>
		</NcNoteCard>

		<h4>{{ t('komplettsicherung', 'What happens') }}</h4>
		<ol class="ks-folge">
			<li>{{ t('komplettsicherung', 'Nextcloud goes into maintenance mode. Nobody can use it until the restore is finished.') }}</li>
			<li>{{ t('komplettsicherung', 'Files, accounts, shares, calendars, apps and settings are replaced by those from the backup. Everything that was changed since then is no longer visible.') }}</li>
			<li>{{ t('komplettsicherung', 'The current state is kept on this server as a safety copy, so that you can undo the restore.') }}</li>
			<li v-if="vorschau.upgrade">
				{{ t('komplettsicherung', 'The backup is from Nextcloud {old}, this server runs {new}. The database is updated at the end.', { old: vorschau.version, new: vorschau.server }) }}
			</li>
			<li v-if="vorschau.andere_datenbank">
				{{ t('komplettsicherung', 'The backup comes from another type of database and is converted.') }}
			</li>
			<li>{{ t('komplettsicherung', 'You may have to sign in again, with an account and password from the backup.') }}</li>
		</ol>
		<dl class="ks-zeilen">
			<div>
				<dt>{{ t('komplettsicherung', 'Size') }}</dt>
				<dd>{{ groesse(vorschau.groesse) }}</dd>
			</div>
			<div>
				<dt>{{ t('komplettsicherung', 'Free space needed') }}</dt>
				<dd>{{ vorschau.platz_frei < 0 ? groesse(vorschau.platz_noetig) : t('komplettsicherung', '{needed}, {free} are free', { needed: groesse(vorschau.platz_noetig), free: groesse(vorschau.platz_frei) }) }}</dd>
			</div>
			<div v-if="vorschau.ausgelassen.length > 0">
				<dt>{{ t('komplettsicherung', 'Settings not taken over') }}</dt>
				<dd translate="no">
					{{ vorschau.ausgelassen.join(', ') }}
				</dd>
			</div>
		</dl>

		<form v-if="vorschau.probleme.length === 0"
			class="ks-formular ks-bestaetigen"
			novalidate
			@submit.prevent="los">
			<NcCheckboxRadioSwitch v-if="vorschau.sitzungen > 0"
				v-model="abmelden"
				:description="t('komplettsicherung', 'Otherwise sign-ins and app passwords from the backup work again, including those that were revoked since then. Choose this if an account or device was stolen.')">
				{{ t('komplettsicherung', 'Sign out all devices and apps') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-if="vorschau.beschaedigt" v-model="trotzSchaden">
				{{ trotzdem() }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="datumStimmt">
				{{ t('komplettsicherung', 'Yes, go back to {date}. Changes made after that are lost.', { date: zeitpunkt(vorschau.zeit) }) }}
			</NcCheckboxRadioSwitch>
			<NcTextField v-model="getippt"
				:label="t('komplettsicherung', 'Type {word} to confirm', { word: WORT })"
				autocomplete="off"
				autocapitalize="characters"
				spellcheck="false" />
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton type="submit" variant="error" :disabled="laeuft || !zugestimmt">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ t('komplettsicherung', 'Restore this Nextcloud') }}
				</NcButton>
			</div>
		</form>
	</div>
</template>

<script setup lang="ts">
import type { Lage, Vorschau } from '../typen.ts'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Fehlerkasten from './Fehlerkasten.vue'
import { adresse } from '../adresse.ts'
import { fehlerAus, mitPasswort } from '../api.ts'
import { dauer, groesse, zahl, zeitpunkt } from '../format.ts'
import { beschaedigt, trotzdem } from '../hinweise.ts'
import { n, t } from '../l10n.ts'
import { nutzeAktion, uebernehmen } from '../lager.ts'
import { SCHADEN } from '../logik.ts'

const props = defineProps<{ vorschau: Vorschau }>()
const emit = defineEmits<{ schaden: [] }>()

const { laeuft, fehler, tun } = nutzeAktion()
// TRANSLATORS Word the administrator has to type before everything is replaced. Short, in capital letters.
const WORT = t('komplettsicherung', 'RESTORE')
const abmelden = ref(false)
const datumStimmt = ref(false)
const trotzSchaden = ref(false)
const getippt = ref('')
const zugestimmt = computed(() => datumStimmt.value && (!props.vorschau.beschaedigt || trotzSchaden.value) && getippt.value.trim().toUpperCase() === WORT.toUpperCase())

function los(): Promise<boolean> {
	const daten = { stand: props.vorschau.stand, abmelden: abmelden.value, trotz_schaden: props.vorschau.beschaedigt && trotzSchaden.value }
	return tun(async () => {
		try {
			await mitPasswort(async (post) => uebernehmen(await post<{ lage: Lage }>('api/ganz/starten', daten)))
		} catch (e) {
			if (fehlerAus(e).code === SCHADEN) {
				// Seit der Vorschau gefunden: Warnung und Zustimmung erscheinen erst jetzt
				emit('schaden')
			}
			throw e
		}
	})
}
</script>
