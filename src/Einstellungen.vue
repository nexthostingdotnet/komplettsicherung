<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ks">
		<div v-if="lage === null" class="ks-laden">
			<template v-if="lager.fehler">
				<h2>{{ t('komplettsicherung', 'Complete Backup') }}</h2>
				<Fehlerkasten :fehler="lager.fehler" />
				<NcButton variant="primary" @click="laden">
					{{ t('komplettsicherung', 'Try again') }}
				</NcButton>
			</template>
			<NcLoadingIcon v-else :size="44" :name="t('komplettsicherung', 'Loading…')" />
		</div>

		<template v-else>
			<NcNoteCard v-if="lager.nh?.testserver" type="warning">
				{{ t('komplettsicherung', 'Test mode: connections go to {address} instead of nexthosting.net.', { address: lager.nh.testserver }) }}
			</NcNoteCard>
			<NcNoteCard v-if="lage.hindernis" type="error">
				{{ lage.hindernis.text }}
			</NcNoteCard>
			<NcNoteCard v-if="lager.fehler && (lager.wegSeit === null || ort.seite !== 'restore')" type="warning" role="alert">
				{{ lager.fehler.message }} {{ lager.wegSeit === null ? '' : t('komplettsicherung', 'This page keeps trying.') }}
			</NcNoteCard>

			<Einrichtung v-if="einrichten" :lage="lage" />
			<Schluesselschritt v-else-if="schluessel" />
			<template v-else>
				<h2>{{ t('komplettsicherung', 'Complete Backup') }}</h2>
				<nav class="ks-reiter" :aria-label="t('komplettsicherung', 'Complete Backup')">
					<ul>
						<li v-for="r in reiter" :key="r.seite">
							<a :href="adresse(r.seite)" :aria-current="ort.seite === r.seite ? 'page' : undefined">{{ r.titel }}</a>
						</li>
					</ul>
				</nav>
				<component :is="ansicht" :lage="lage" />
			</template>
		</template>

		<NcDialog :open="rueckfrage.offen"
			:name="rueckfrage.titel"
			size="normal"
			@update:open="beantworten(false)">
			<p v-for="absatz in rueckfrage.text" :key="absatz" class="ks-absatz">
				{{ absatz }}
			</p>
			<template #actions>
				<NcButton @click="beantworten(false)">
					{{ t('komplettsicherung', 'Cancel') }}
				</NcButton>
				<NcButton :variant="rueckfrage.gefaehrlich ? 'error' : 'primary'" @click="beantworten(true)">
					{{ rueckfrage.ja }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import type { Seite } from './adresse.ts'
import { computed, onBeforeUnmount, onMounted } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import Einrichtung from './seiten/Einrichtung.vue'
import Optionen from './seiten/Optionen.vue'
import Rueckholung from './seiten/Rueckholung.vue'
import Sicherungen from './seiten/Sicherungen.vue'
import Speicher from './seiten/Speicher.vue'
import Uebersicht from './seiten/Uebersicht.vue'
import Fehlerkasten from './teile/Fehlerkasten.vue'
import Schluesselschritt from './teile/Schluesselschritt.vue'
import { adresse, gehe, mithoeren, ort } from './adresse.ts'
import { beantworten, rueckfrage } from './frage.ts'
import { t } from './l10n.ts'
import { laden, lager, nhLaden, rueckkehr, rueckkehrLesen, schluessel, taktStarten } from './lager.ts'
import { schritt } from './logik.ts'

const ANSICHTEN = { overview: Uebersicht, backups: Sicherungen, restore: Rueckholung, storage: Speicher, settings: Optionen }

const reiter: { seite: Seite, titel: string }[] = [
	{ seite: 'overview', titel: t('komplettsicherung', 'Overview') },
	{ seite: 'backups', titel: t('komplettsicherung', 'Backups') },
	{ seite: 'restore', titel: t('komplettsicherung', 'Restore') },
	{ seite: 'storage', titel: t('komplettsicherung', 'Storage') },
	{ seite: 'settings', titel: t('komplettsicherung', 'Settings') },
]

const lage = computed(() => lager.lage)
const einrichten = computed(() => lage.value !== null && schritt(lage.value, lager.nh) !== 'fertig')
const ansicht = computed(() => ANSICHTEN[ort.value.seite])

let aufhoeren: (() => void)[] = []
onMounted(async () => {
	rueckkehrLesen()
	aufhoeren = [mithoeren()]
	// Zurück vom Shop: Was dabei herauskam, steht beim Speicher (während der Einrichtung zeigt es ihr zweiter Schritt)
	if (rueckkehr.value !== '') {
		gehe('storage')
	}
	// Erst beides, dann zeigen: Der Schritt der Einrichtung hängt auch an Nexthosting
	await nhLaden()
	await laden()
	aufhoeren.push(taktStarten())
})
onBeforeUnmount(() => aufhoeren.forEach((f) => f()))
</script>
