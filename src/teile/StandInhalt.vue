<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section aria-labelledby="ks-stand-titel">
		<NcButton variant="tertiary" :href="adresse('backups')" target="_self">
			<template #icon>
				<NcIconSvgWrapper :path="ZURUECK" :size="20" directional />
			</template>
			{{ t('komplettsicherung', 'All backups') }}
		</NcButton>
		<div class="ks-standkopf">
			<div>
				<h3 id="ks-stand-titel">
					{{ t('komplettsicherung', 'Backup of {date}', { date: zeitpunkt(stand.zeit) }) }}
				</h3>
				<p>
					{{ dateien(stand.zaehler.dateien ?? 0) }}, {{ groesse(stand.zaehler.bytes ?? 0) }}, Nextcloud {{ stand.nextcloud_version }}
				</p>
				<p v-if="stand.fremd" class="ks-leise">
					{{ vonAnderem() }}
				</p>
			</div>
			<NcButton :href="adresse('restore', stand.id)" target="_self">
				{{ t('komplettsicherung', 'Restore everything') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="stand.beschaedigt" type="error">
			<p>{{ beschaedigt() }}</p>
		</NcNoteCard>
		<NcNoteCard v-else-if="stand.ungeklaert" type="warning">
			<p>{{ ungeklaert() }}</p>
		</NcNoteCard>
		<NcNoteCard v-if="fehlt.length > 0" type="warning">
			<p>{{ t('komplettsicherung', 'This backup is not complete.') }}</p>
			<Hinweisliste :hinweise="fehlt" />
		</NcNoteCard>
		<NcNoteCard v-if="!stand.db_genau" type="info">
			{{ t('komplettsicherung', 'The database could not be read at one single point in time. Entries made during the backup can be missing in places.') }}
		</NcNoteCard>
		<details v-if="sonst.length > 0" class="ks-mehr">
			<summary>{{ n('komplettsicherung', '%n note about this backup', '%n notes about this backup', sonst.length) }}</summary>
			<Hinweisliste :hinweise="sonst" />
		</details>

		<NcNoteCard v-if="lage.verschluesselung" type="info">
			{{ t('komplettsicherung', 'Server-side encryption is turned on. You can look into the backup, but only restore it as a whole.') }}
		</NcNoteCard>

		<nav class="ks-weg" :aria-label="t('komplettsicherung', 'Folder in the backup')">
			<ol>
				<li>
					<a :href="adresse('backups', stand.id)" :aria-current="pfad === '' ? 'page' : undefined">{{ t('komplettsicherung', 'Contents') }}</a>
				</li>
				<li v-for="(k, i) in kruemel" :key="k.pfad">
					<a :href="adresse('backups', stand.id, k.pfad)" :aria-current="i === kruemel.length - 1 ? 'page' : undefined">{{ namen[k.pfad] ?? k.titel }}</a>
				</li>
			</ol>
		</nav>

		<form v-if="pfad !== ''"
			class="ks-suche"
			role="search"
			@submit.prevent="suchen">
			<NcTextField v-model="begriff"
				type="search"
				:label="t('komplettsicherung', 'Search in this folder and below')"
				autocomplete="off"
				spellcheck="false" />
			<NcButton type="submit" :disabled="begriff.trim() === '' || sucht">
				<template #icon>
					<NcIconSvgWrapper :path="SUCHE" />
				</template>
				{{ t('komplettsicherung', 'Search') }}
			</NcButton>
			<NcButton v-if="treffer !== null" variant="tertiary" @click="sucheEnde">
				{{ sucht ? t('komplettsicherung', 'Stop') : t('komplettsicherung', 'Clear search') }}
			</NcButton>
		</form>
		<p v-if="treffer !== null" role="status">
			{{ sucht ? t('komplettsicherung', 'Searching… {files} looked at so far', { files: dateien(durchsucht) }) : suchsatz }}
		</p>

		<Fehlerkasten :fehler="fehler" />
		<p v-if="laeuft && eintraege.length === 0" role="status" class="ks-warten">
			<NcLoadingIcon />
			{{ t('komplettsicherung', 'Loading…') }}
		</p>

		<div v-if="wahl.length > 0" class="ks-auswahl" role="status">
			<span>{{ n('komplettsicherung', '%n item selected', '%n items selected', wahl.length) }}</span>
			<NcButton variant="primary" :disabled="gesperrt" @click="dialog = true">
				{{ t('komplettsicherung', 'Restore') }}
			</NcButton>
			<NcButton variant="tertiary" @click="wahl = []">
				{{ t('komplettsicherung', 'Clear selection') }}
			</NcButton>
		</div>

		<ul v-if="zeilen.length > 0" class="ks-liste ks-inhalt">
			<li v-for="e in zeilen" :key="e.pfad" class="ks-inhalt__zeile">
				<NcCheckboxRadioSwitch v-if="waehlbar"
					:model-value="wahl.includes(e.pfad)"
					:aria-label="t('komplettsicherung', 'Select {name}', { name: benannt(e) })"
					@update:model-value="waehlen(e, $event)" />
				<component :is="e.art === 'ordner' ? 'a' : 'span'" class="ks-inhalt__name" :href="e.art === 'ordner' ? adresse('backups', stand.id, e.pfad) : undefined">
					<NcIconSvgWrapper :path="e.art === 'ordner' ? ORDNER : e.art === 'link' ? VERWEIS : DATEI" :size="20" />
					<span>{{ benannt(e) }}<small v-if="treffer !== null">{{ ortVon(e) }}</small></span>
				</component>
				<span class="ks-inhalt__zahl">{{ e.art === 'ordner' ? '' : groesse(e.groesse) }}</span>
				<span class="ks-inhalt__zahl ks-inhalt__zeit">{{ e.mtime > 0 && e.art !== 'ordner' ? zeitpunkt(e.mtime) : '' }}</span>
			</li>
		</ul>
		<p v-else-if="treffer === null && !laeuft && !fehler">
			{{ t('komplettsicherung', 'This folder is empty.') }}
		</p>
		<div v-if="weiter !== null && treffer === null" class="ks-knoepfe">
			<NcButton :disabled="laeuft" @click="laden(weiter)">
				{{ t('komplettsicherung', 'Show more') }}
			</NcButton>
		</div>

		<Holdialog v-if="dialog"
			:stand="stand"
			:pfade="wahl"
			@zu="dialog = false"
			@begonnen="begonnen" />
	</section>
</template>

<script setup lang="ts">
import type { Eintrag, Lage, Stand } from '../typen.ts'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Fehlerkasten from './Fehlerkasten.vue'
import Hinweisliste from './Hinweisliste.vue'
import Holdialog from './Holdialog.vue'
import { adresse, gehe } from '../adresse.ts'
import { api, fehlerAus } from '../api.ts'
import { dateien, groesse, zahl, zeitpunkt } from '../format.ts'
import { beschaedigt, hinweis, ungeklaert, vonAnderem } from '../hinweise.ts'
import { DATEI, ORDNER, SUCHE, VERWEIS, ZURUECK } from '../icons.ts'
import { n, t } from '../l10n.ts'
import { nutzeAktion } from '../lager.ts'
import { beschaeftigt } from '../logik.ts'
import { eltern, sortiert, titel, weg } from '../pfade.ts'

const props = defineProps<{ stand: Stand, pfad: string, lage: Lage }>()

const HOECHSTENS = 200

const { laeuft, fehler, tun } = nutzeAktion()
const eintraege = ref<Eintrag[]>([])
const weiter = ref<string | null>(null)
const wahl = ref<string[]>([])
const dialog = ref(false)
/** Namen der Konten für die Brotkrumen */
const namen = reactive<Record<string, string>>({})

const begriff = ref('')
const treffer = ref<Eintrag[] | null>(null)
const sucht = ref(false)
const durchsucht = ref(0)
const unlesbar = ref(0)
const mehr = ref(false)
let suchlauf = 0

const alle = props.stand.hinweise.map(hinweis)
const fehlt = alle.filter((h) => h.fehlt)
const sonst = alle.filter((h) => !h.fehlt)
const kruemel = computed(() => weg(props.pfad))
const zeilen = computed(() => treffer.value ?? eintraege.value)
const gesperrt = computed(() => beschaeftigt(props.lage))
const waehlbar = computed(() => props.pfad !== '' && !props.lage.verschluesselung)

watch(() => props.pfad, () => {
	suchlauf++
	sucht.value = false
	treffer.value = null
	begriff.value = ''
	wahl.value = []
	eintraege.value = []
	laden(null)
}, { immediate: true })
onBeforeUnmount(sucheEnde)

async function laden(nach: string | null): Promise<void> {
	const pfad = props.pfad
	await tun(async () => {
		const a = await api<{ eintraege: Eintrag[], weiter: string | null }>('get', 'api/staende/ordner', { stand: props.stand.id, pfad, ...(nach === null ? {} : { nach }) })
		if (pfad !== props.pfad) {
			return
		}
		eintraege.value = nach === null ? sortiert(a.eintraege) : [...eintraege.value, ...a.eintraege]
		weiter.value = a.weiter
		for (const e of a.eintraege) {
			if (e.konto !== null) {
				namen[e.pfad] = titel(e.pfad, e.name, e.konto)
			}
		}
	})
	// Während des Ladens wurde weitergeklickt
	if (pfad !== props.pfad) {
		await laden(null)
	}
}

function benannt(e: Eintrag): string {
	return titel(e.pfad, e.name, e.konto)
}

function ortVon(e: Eintrag): string {
	return weg(eltern(e.pfad)).slice(kruemel.value.length).map((k) => k.titel).join(' / ')
}

function waehlen(e: Eintrag, an: boolean): void {
	wahl.value = an ? [...wahl.value, e.pfad] : wahl.value.filter((p) => p !== e.pfad)
}

async function suchen(): Promise<void> {
	const lauf = ++suchlauf
	treffer.value = []
	wahl.value = []
	durchsucht.value = 0
	unlesbar.value = 0
	mehr.value = false
	sucht.value = true
	fehler.value = null
	let ab: string | null = null
	try {
		do {
			const a: { treffer: Eintrag[], weiter: string | null, durchsucht: number, unlesbar: number } = await api('get', 'api/staende/suche',
				{ stand: props.stand.id, begriff: begriff.value.trim(), in: props.pfad, ...(ab === null ? {} : { ab }) })
			if (lauf !== suchlauf) {
				return
			}
			treffer.value = [...treffer.value, ...a.treffer]
			durchsucht.value += a.durchsucht
			unlesbar.value += a.unlesbar
			ab = a.weiter
			if (treffer.value.length >= HOECHSTENS && ab !== null) {
				mehr.value = true
				break
			}
		} while (ab !== null)
	} catch (e) {
		if (lauf === suchlauf) {
			fehler.value = fehlerAus(e)
		}
	} finally {
		if (lauf === suchlauf) {
			sucht.value = false
		}
	}
}

/** Laufende Suche anhalten (Treffer bleiben stehen) oder eine beendete schließen */
function sucheEnde(): void {
	suchlauf++
	if (sucht.value) {
		sucht.value = false
	} else {
		treffer.value = null
	}
}

const suchsatz = computed(() => {
	const z = treffer.value?.length ?? 0
	return [
		z === 0 ? t('komplettsicherung', 'Nothing found.') : n('komplettsicherung', '{count} match.', '{count} matches.', z, { count: zahl(z) }),
		mehr.value ? t('komplettsicherung', 'There are more. Search for a longer part of the name.') : '',
		unlesbar.value > 0 ? n('komplettsicherung', '%n folder could not be read.', '%n folders could not be read.', unlesbar.value) : '',
	].filter((x) => x !== '').join(' ')
})

function begonnen(): void {
	dialog.value = false
	wahl.value = []
	gehe('overview')
}
</script>
