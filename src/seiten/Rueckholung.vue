<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section aria-labelledby="ks-ganz-titel">
		<h3 id="ks-ganz-titel">
			{{ t('komplettsicherung', 'Restore the whole Nextcloud') }}
		</h3>

		<div v-if="weg" class="ks-kasten" role="status">
			<p class="ks-lauf__phase">
				{{ t('komplettsicherung', 'Nextcloud is being restored') }}
			</p>
			<p>{{ t('komplettsicherung', 'It is in maintenance mode and does not answer. This is normal. Keep this page open, it continues by itself. Duration so far: {duration}.', { duration: dauer(uhr - (lager.wegSeit ?? uhr)) }) }}</p>
			<div class="ks-lauf__balken" aria-hidden="true" />
		</div>

		<div v-else-if="g.wartet || g.arbeitet" class="ks-kasten">
			<div class="ks-lauf__kopf">
				<div role="status">
					<p class="ks-lauf__phase">
						{{ g.arbeitet ? (g.schritt_text ?? t('komplettsicherung', 'Working')) : wartetext }}
					</p>
					<p class="ks-leise">
						{{ g.arbeitet ? fortschritt : g.auftrag === 'aufraeumen' ? t('komplettsicherung', 'Nextcloud does this in the background. You can close this page.') : t('komplettsicherung', 'Nextcloud then goes into maintenance mode. Tell the people who are using it.') }}
					</p>
				</div>
				<NcButton v-if="g.wartet && !g.arbeitet" :disabled="laeuft" @click="abbrechen">
					{{ t('komplettsicherung', 'Cancel') }}
				</NcButton>
			</div>
			<div class="ks-lauf__balken" :class="{ 'ks-lauf__balken--ruht': !g.arbeitet }" aria-hidden="true" />
		</div>

		<template v-else-if="g.offen">
			<NcNoteCard type="error">
				<p>{{ t('komplettsicherung', 'The restore was interrupted.') }} {{ g.fehler_text }}</p>
				<p>{{ t('komplettsicherung', 'Continue it, or go back to the state before the restore.') }}</p>
			</NcNoteCard>
			<NcCheckboxRadioSwitch v-if="g.fehler === SCHADEN" v-model="trotzSchaden">
				{{ trotzdem() }}
			</NcCheckboxRadioSwitch>
			<div class="ks-knoepfe">
				<NcButton variant="primary" :disabled="laeuft || (g.fehler === SCHADEN && !trotzSchaden)" @click="fortsetzen">
					{{ t('komplettsicherung', 'Continue') }}
				</NcButton>
				<NcButton :disabled="laeuft" @click="zurueck">
					{{ t('komplettsicherung', 'Undo') }}
				</NcButton>
			</div>
		</template>

		<template v-else>
			<div v-if="g.zustand === 'fertig'" class="ks-kasten">
				<p class="ks-lauf__phase">
					{{ t('komplettsicherung', 'This Nextcloud was restored') }}
				</p>
				<p>{{ t('komplettsicherung', 'Check whether everything is as expected. The state before the restore is still on this server as a safety copy and takes up space.') }}</p>
				<p v-if="g.luecken > 0">
					{{ n('komplettsicherung', '{count} file or folder could not be restored or was not taken over.', '{count} files or folders could not be restored or were not taken over.', g.luecken, { count: zahl(g.luecken) }) }}
					{{ t('komplettsicherung', 'The names are in this file on the server:') }}
					<span class="ks-server" translate="no">{{ g.liste }}</span>
				</p>
				<details v-if="g.hinweise.length > 0" class="ks-mehr">
					<summary>{{ n('komplettsicherung', '%n note about the database', '%n notes about the database', g.hinweise.length) }}</summary>
					<ul class="ks-punkte ks-punkte--saetze">
						<li v-for="h in g.hinweise" :key="h">
							{{ h }}
						</li>
					</ul>
				</details>
				<p v-if="g.danach">
					{{ g.danach }}
				</p>
				<p v-if="g.abgemeldet">
					{{ t('komplettsicherung', 'All devices and apps were signed out. Everyone has to sign in again.') }}
				</p>
				<div class="ks-knoepfe">
					<NcButton :disabled="laeuft" @click="aufraeumen">
						{{ t('komplettsicherung', 'Everything is fine, delete the safety copy') }}
					</NcButton>
					<NcButton :disabled="laeuft" @click="zurueck">
						{{ t('komplettsicherung', 'Undo the restore') }}
					</NcButton>
				</div>
			</div>
			<NcNoteCard v-else-if="g.zustand === 'zurueckgenommen'" type="info">
				<p>{{ t('komplettsicherung', 'The last restore was undone. This Nextcloud is in the state it was in before.') }}</p>
				<p v-if="g.rest !== ''">
					{{ t('komplettsicherung', 'The files from the time after the restore are still in this folder on the server. Delete it when nobody needs them any more:') }}
					<span class="ks-server" translate="no">{{ g.rest }}</span>
				</p>
			</NcNoteCard>
			<!-- „Dieser Sicherung“ stimmt nur, solange sie auch gewählt ist -->
			<NcNoteCard v-if="g.fehler_text && !(g.fehler === SCHADEN && gewaehlt && gewaehlt !== g.stand)" type="error">
				{{ g.fehler_text }}
			</NcNoteCard>

			<template v-if="g.zustand !== 'fertig'">
				<p>{{ t('komplettsicherung', 'For the worst case: a failed update, a lost server, or a new empty Nextcloud. First you see what will happen, then you decide. If you only need single files, open them in a backup.') }} <a :href="adresse('backups')">{{ t('komplettsicherung', 'Open backups') }}</a></p>
				<NcNoteCard v-if="lage.cron.modus !== 'cron'" type="info">
					{{ t('komplettsicherung', 'From this page, a full restore needs the background job mode “Cron”. You can use the command line below instead.') }}
				</NcNoteCard>
				<p v-if="staendeAktion.laeuft.value" role="status" class="ks-warten">
					<NcLoadingIcon />
					{{ t('komplettsicherung', 'Loading the list from the storage…') }}
				</p>
				<Fehlerkasten :fehler="staendeAktion.fehler.value" />
				<p v-if="staende !== null && auswahl.length === 0">
					{{ t('komplettsicherung', 'There is no backup to restore from yet.') }}
				</p>
				<NcSelect v-if="auswahl.length > 0"
					class="ks-standwahl"
					:input-label="t('komplettsicherung', 'Go back to the backup of')"
					:options="auswahl"
					:model-value="auswahl.find((a) => a.id === gewaehlt) ?? null"
					:clearable="false"
					:searchable="false"
					@update:model-value="gehe('restore', $event?.id ?? '')" />

				<p v-if="vorschauAktion.laeuft.value" role="status" class="ks-warten">
					<NcLoadingIcon />
					{{ t('komplettsicherung', 'Checking what a restore would do. Nothing is changed…') }}
				</p>
				<Fehlerkasten :fehler="vorschauAktion.fehler.value" />
				<Vorschaukarte v-if="vorschau && !vorschauAktion.laeuft.value"
					:key="vorschau.stand"
					:vorschau="vorschau"
					@schaden="vorschau.beschaedigt = true" />
			</template>
		</template>
		<Fehlerkasten :fehler="fehler" />

		<details class="ks-mehr ks-notweg" :open="wegLange || g.offen">
			<summary>{{ t('komplettsicherung', 'If this page does not work: restore from the command line') }}</summary>
			<Befehl :text="t('komplettsicherung', 'Lists all backups with their IDs:')" :befehl="occ(lage.befehl, 'komplettsicherung:liste')" />
			<Befehl :text="t('komplettsicherung', 'Shows what would happen, without changing anything:')" :befehl="occ(lage.befehl, 'komplettsicherung:wiederherstellen', standname, '--vorschau')" />
			<Befehl :text="t('komplettsicherung', 'Restores this Nextcloud:')" :befehl="occ(lage.befehl, 'komplettsicherung:wiederherstellen', standname)" />
			<Befehl :text="t('komplettsicherung', 'If Nextcloud no longer starts or stays in maintenance mode, this undoes an interrupted restore. It works without Nextcloud:')" :befehl="rettung(lage.befehl, '--zurueck')" />
			<Befehl :text="t('komplettsicherung', 'Or this continues it:')" :befehl="rettung(lage.befehl, '--fortsetzen')" />
			<p class="ks-leise">
				{{ t('komplettsicherung', 'If the server itself is gone: install the same version of Nextcloud on a new one, add this app, connect the same storage and enter the recovery key.') }}
			</p>
		</details>
	</section>
</template>

<script setup lang="ts">
import type { Lage, Stand, Vorschau } from '../typen.ts'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import Befehl from '../teile/Befehl.vue'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import Vorschaukarte from '../teile/Vorschaukarte.vue'
import { adresse, gehe, ort } from '../adresse.ts'
import { api, mitPasswort } from '../api.ts'
import { dateien, dauer, groesse, zahl, zeitpunkt } from '../format.ts'
import { fragen } from '../frage.ts'
import { standmangel, trotzdem, vonAnderem } from '../hinweise.ts'
import { n, t } from '../l10n.ts'
import { lager, nutzeAktion, uebernehmen } from '../lager.ts'
import { herkunft, neuesterStand, occ, rettung, SCHADEN } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()

const { laeuft, fehler, tun } = nutzeAktion()
const staendeAktion = nutzeAktion()
const vorschauAktion = nutzeAktion()
const staende = ref<Stand[] | null>(null)
const vorschau = ref<Vorschau | null>(null)
const trotzSchaden = ref(false)
const uhr = ref(Date.now() / 1000)
let ticken: ReturnType<typeof setInterval> | undefined

const g = computed(() => props.lage.ganz)
const weg = computed(() => lager.wegSeit !== null)
/** Zehn Minuten ohne Antwort: Dann die Befehle von selbst zeigen */
const wegLange = computed(() => lager.wegSeit !== null && uhr.value - lager.wegSeit > 600)
const neuester = computed(() => neuesterStand(staende.value ?? []))
/** Hielt die letzte Rückholung an, weil ihr Stand beschädigt ist, geht die Frage zuerst um ihn */
const gewaehlt = computed(() => ort.value.stand || (g.value.fehler === SCHADEN && staende.value?.some((s) => s.id === g.value.stand) ? g.value.stand : neuester.value?.id ?? ''))
const standname = computed(() => gewaehlt.value || g.value.stand || 'BACKUP-ID')
const auswahl = computed(() => {
	const gemischt = herkunft(staende.value ?? []) === 'gemischt'
	// Gerade nachgesehen: Die Vorschau weiß es dann schon, die Liste erst beim nächsten Laden
	const v = vorschau.value
	const frisch = (s: Stand): Stand => v?.stand === s.id ? { ...s, beschaedigt: v.beschaedigt, ungeklaert: v.ungeklaert } : s
	return (staende.value ?? []).filter((s) => s.lesbar).map((s) => ({
		id: s.id,
		label: [zeitpunkt(s.zeit), standmangel(frisch(s))?.text, gemischt && s.fremd ? vonAnderem() : ''].filter(Boolean).join(' – '),
	}))
})
const ruht = computed(() => !g.value.wartet && !g.value.arbeitet && !g.value.offen && g.value.zustand !== 'fertig')

const wartetext = computed(() => {
	switch (g.value.auftrag) {
	case 'fortsetzen': return t('komplettsicherung', 'The restore continues within the next 5 minutes')
	case 'zurueck': return t('komplettsicherung', 'The restore is undone within the next 5 minutes')
	case 'aufraeumen': return t('komplettsicherung', 'The safety copy is deleted within the next 5 minutes')
	default: return t('komplettsicherung', 'The restore starts within the next 5 minutes')
	}
})
const fortschritt = computed(() => {
	const f = g.value.fortschritt
	if (f?.tabellen !== undefined) {
		return t('komplettsicherung', '{done} of {total} tables', { done: zahl(f.tabellen), total: zahl(f.gesamt ?? 0) })
	}
	return f?.dateien === undefined ? '' : dateien(f.dateien) + ', ' + groesse(f.bytes ?? 0)
})

onMounted(() => {
	ticken = setInterval(() => {
		uhr.value = Date.now() / 1000
	}, 5000)
})
onBeforeUnmount(() => clearInterval(ticken))

watch(ruht, (an) => {
	if (an) {
		staendeAktion.tun(async () => {
			staende.value = (await api<{ staende: Stand[] }>('get', 'api/staende')).staende.sort((a, b) => b.zeit - a.zeit)
		})
	}
}, { immediate: true })

watch([gewaehlt, ruht], async ([id, an]) => {
	vorschau.value = null
	if (id === '' || !an) {
		return
	}
	await vorschauAktion.tun(async () => {
		vorschau.value = (await api<{ vorschau: Vorschau }>('get', 'api/ganz/vorschau', { stand: id })).vorschau
	})
	// Inzwischen einen anderen Stand gewählt
	if (id !== gewaehlt.value && gewaehlt.value !== '') {
		await vorschauAktion.tun(async () => {
			vorschau.value = (await api<{ vorschau: Vorschau }>('get', 'api/ganz/vorschau', { stand: gewaehlt.value })).vorschau
		})
	}
}, { immediate: true })

function auftrag(was: 'fortsetzen' | 'zurueck' | 'aufraeumen', daten: Record<string, unknown> = {}): Promise<boolean> {
	return tun(() => mitPasswort(async (post) => uebernehmen(await post<{ lage: Lage }>('api/ganz/' + was, daten))))
}

async function fortsetzen(): Promise<void> {
	if (await auftrag('fortsetzen', { trotz_schaden: g.value.fehler === SCHADEN && trotzSchaden.value })) {
		trotzSchaden.value = false
	}
}

async function zurueck(): Promise<void> {
	if (await fragen(t('komplettsicherung', 'Undo the restore?'),
		[t('komplettsicherung', 'This Nextcloud returns to the state before the restore. Changes made since then are no longer there.'), ...(g.value.zustand === 'fertig' ? [t('komplettsicherung', 'The files from this time are kept in a folder on the server.')] : []), t('komplettsicherung', 'It goes into maintenance mode for a short time.')],
		t('komplettsicherung', 'Undo the restore'), true)) {
		await auftrag('zurueck')
	}
}

async function aufraeumen(): Promise<void> {
	if (await fragen(t('komplettsicherung', 'Delete the safety copy?'), t('komplettsicherung', 'After that, the restore can no longer be undone. Your backups are not affected.'), t('komplettsicherung', 'Delete the safety copy'), true)) {
		await auftrag('aufraeumen')
	}
}

function abbrechen(): Promise<boolean> {
	return tun(async () => uebernehmen(await api('post', 'api/ganz/abbrechen')))
}
</script>
