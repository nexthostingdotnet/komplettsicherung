<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<section class="ks-antwort" :class="['ks-antwort--' + z, { 'ks-antwort--laeuft': lage.offen }]">
			<NcIconSvgWrapper class="ks-antwort__bild" :path="bild" :size="44" />
			<div class="ks-antwort__text">
				<h3>{{ satz }}</h3>
				<p>{{ zusatz }}</p>
			</div>
			<NcButton v-if="lage.fuehrung?.getrennt"
				variant="primary"
				:href="adresse('storage')"
				target="_self">
				{{ t('komplettsicherung', 'Go to storage') }}
			</NcButton>
			<NcButton v-else-if="!lage.offen"
				:variant="z === 'gut' ? 'secondary' : 'primary'"
				:disabled="laeuft || gesperrt"
				@click="los">
				<template v-if="laeuft" #icon>
					<NcLoadingIcon />
				</template>
				{{ z === 'fremd' ? t('komplettsicherung', 'Continue the backup here') : t('komplettsicherung', 'Back up now') }}
			</NcButton>
		</section>
		<Fehlerkasten :fehler="fehler" />

		<Laufkarte v-if="lage.offen" :lage="lage" :lauf="lage.offen" />
		<Holergebnis v-if="holung && lage.offen?.aufgabe !== 'holen'" :lauf="holung" :jetzt="lage.jetzt" />

		<section v-if="liste.length > 0" class="ks-probleme" :aria-label="t('komplettsicherung', 'Notes')">
			<NcNoteCard v-for="(p, i) in liste" :key="p.code + i" :type="p.art">
				<p>{{ p.text }}</p>
				<p v-if="p.rat">
					{{ p.rat }}
				</p>
				<p v-if="p.folge">
					{{ p.folge }}
				</p>
				<p v-if="p.weiter">
					<a v-if="p.weiter.adresse.startsWith('http')"
						:href="p.weiter.adresse"
						target="_blank"
						rel="noopener noreferrer">{{ p.weiter.titel }}</a>
					<a v-else :href="p.weiter.adresse.startsWith('/') ? generateUrl(p.weiter.adresse) : p.weiter.adresse">{{ p.weiter.titel }}</a>
				</p>
			</NcNoteCard>
		</section>

		<Tagesreihe v-if="lage.laeufe.some((l) => l.aufgabe === 'sichern' && l.beendet !== null)" :tage="tage(lage)" />

		<section aria-labelledby="ks-genau-titel">
			<h3 id="ks-genau-titel">
				{{ t('komplettsicherung', 'Details') }}
			</h3>
			<dl class="ks-zeilen">
				<div v-if="letzte">
					<dt>{{ t('komplettsicherung', 'Last backup') }}</dt>
					<dd>
						<a v-if="letzte.ergebnis.stand" :href="adresse('backups', letzte.ergebnis.stand)">{{ satzanfang(wann(letzte.beendet ?? 0, lage.jetzt)) }}</a>
						<span>{{ umfang }}</span>
					</dd>
				</div>
				<div>
					<dt>{{ t('komplettsicherung', 'Next backup') }}</dt>
					<dd>{{ lage.naechster === null || z === 'fremd' ? t('komplettsicherung', 'Not scheduled') : satzanfang(wann(lage.naechster, lage.jetzt)) }}</dd>
				</div>
				<div>
					<dt>{{ t('komplettsicherung', 'Checked') }}</dt>
					<dd>
						<ul v-if="pruefungen.length > 0" class="ks-schlicht">
							<li v-for="p in pruefungen" :key="p">
								{{ p }}
							</li>
						</ul>
						<span v-else>{{ t('komplettsicherung', 'Not yet. After every backup the app checks by itself whether everything has arrived.') }}</span>
					</dd>
				</div>
				<div>
					<dt>{{ t('komplettsicherung', 'Storage') }}</dt>
					<dd>
						<a :href="adresse('storage')">{{ speichername() }}</a>
						<span>{{ platz }}</span>
					</dd>
				</div>
			</dl>
		</section>
	</div>
</template>

<script setup lang="ts">
import type { Lage } from '../typen.ts'
import { generateUrl } from '@nextcloud/router'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import Holergebnis from '../teile/Holergebnis.vue'
import Laufkarte from '../teile/Laufkarte.vue'
import Tagesreihe from '../teile/Tagesreihe.vue'
import { adresse } from '../adresse.ts'
import { api } from '../api.ts'
import { dateien, dauer, groesse, satzanfang, wann } from '../format.ts'
import { weiterfuehrenFragen } from '../fuehrung.ts'
import { fremdtitel } from '../hinweise.ts'
import { FEHLER, GUT, UHR, WARNUNG } from '../icons.ts'
import { n, t } from '../l10n.ts'
import { lager, nutzeAktion, speichername, uebernehmen } from '../lager.ts'
import { beschaeftigt, letzteHolung, letzteSicherung, tage, zustand } from '../logik.ts'
import { probleme } from '../probleme.ts'

const props = defineProps<{ lage: Lage }>()
const { laeuft, fehler, tun } = nutzeAktion()

const letzte = computed(() => letzteSicherung(props.lage))
const liste = computed(() => probleme(props.lage, lager.nh))
/** Gesichert, aber etwas gefährdet die nächste Sicherung oder die vorhandenen: dann kein grüner Haken */
const z = computed(() => {
	const roh = zustand(props.lage)
	return roh === 'gut' && liste.value.some((p) => p.art === 'error') ? 'gefahr' : roh
})
const gesperrt = computed(() => beschaeftigt(props.lage) || props.lage.hindernis !== null || props.lage.fragen.length > 0)
/** Ergebnis der letzten Rückholung, einen Tag lang */
const holung = computed(() => {
	const l = letzteHolung(props.lage)
	return l !== null && props.lage.jetzt - (l.beendet ?? 0) < 86400 ? l : null
})

/** Die allererste Sicherung ist schon unterwegs: kein Grund zur Sorge */
const erste = computed(() => z.value === 'nie' && props.lage.offen?.aufgabe === 'sichern')
const bild = computed(() => erste.value ? UHR : z.value === 'gut' ? GUT : (z.value === 'nie' || z.value === 'alt' ? FEHLER : WARNUNG))
const satz = computed(() => {
	switch (z.value) {
	case 'gut': return t('komplettsicherung', 'Your Nextcloud is backed up')
	case 'gefahr': return t('komplettsicherung', 'Your Nextcloud is backed up, but there is a problem')
	case 'luecken': return t('komplettsicherung', 'Your Nextcloud is backed up, but not completely')
	case 'nie': return erste.value ? t('komplettsicherung', 'Your first backup is on its way') : t('komplettsicherung', 'Your Nextcloud is not backed up yet')
	case 'fremd': return fremdtitel(props.lage)
	case 'aus': return t('komplettsicherung', 'Your last backup is getting old')
	default: return t('komplettsicherung', 'Your Nextcloud is not backed up at the moment')
	}
})
const zusatz = computed(() => {
	if (props.lage.fuehrung) {
		return props.lage.fuehrung.text
	}
	if (props.lage.letzte_gute === 0) {
		return z.value === 'nie' ? t('komplettsicherung', 'The first backup to this storage takes the longest. After that, only changes are uploaded.') : t('komplettsicherung', 'There is no complete backup yet.')
	}
	const seit = wann(props.lage.letzte_gute, props.lage.jetzt)
	return props.lage.jetzt - props.lage.letzte_gute > 172800
		? t('komplettsicherung', 'Last complete backup: {when}, {duration} ago.', { when: seit, duration: dauer(props.lage.jetzt - props.lage.letzte_gute) })
		: t('komplettsicherung', 'Last complete backup: {when}.', { when: seit })
})

const umfang = computed(() => {
	const e = letzte.value?.ergebnis
	return t('komplettsicherung', '{files}, {size}, of which {new} new', { files: dateien(e?.zaehler?.dateien ?? 0), size: groesse(e?.zaehler?.bytes ?? 0), new: groesse(e?.neu_bytes ?? 0) })
})

const pruefungen = computed(() => {
	const p = props.lage.pruefung
	const aus: string[] = []
	if (p.auflistung) {
		aus.push(p.auflistung.fehlend + p.auflistung.falsch + p.auflistung.stand_fehlt === 0
			? t('komplettsicherung', '{when}: all data is present in the storage.', { when: wann(p.auflistung.zeit, props.lage.jetzt) })
			: t('komplettsicherung', '{when}: data is missing in the storage.', { when: wann(p.auflistung.zeit, props.lage.jetzt) }))
	}
	if (p.lesen && p.lesen.packs > 0) {
		aus.push(p.lesen.fehler === 0
			? t('komplettsicherung', '{when}: samples read back from the storage, no errors.', { when: wann(p.lesen.zeit, props.lage.jetzt) })
			: t('komplettsicherung', '{when}: samples read back from the storage, with errors.', { when: wann(p.lesen.zeit, props.lage.jetzt) }))
	}
	if (p.probe && p.probe.dateien > 0) {
		const when = wann(p.probe.zeit, props.lage.jetzt)
		aus.push(p.probe.fehler === 0
			? n('komplettsicherung', '{when}: %n file restored as a test, no errors.', '{when}: %n files restored as a test, no errors.', p.probe.dateien, { when })
			: n('komplettsicherung', '{when}: %n file restored as a test, with errors.', '{when}: %n files restored as a test, with errors.', p.probe.dateien, { when }))
	}
	return aus.map(satzanfang)
})

const platz = computed(() => {
	const s = lager.nh?.stand
	if (lager.nh?.verbindung?.ziel_aktiv && s?.speicher && s.speicher.belegt !== null && s.speicher.paket !== null) {
		return t('komplettsicherung', '{used} of {total} used', { used: groesse(s.speicher.belegt, 1000), total: groesse(s.speicher.paket, 1000) })
	}
	const { belegt, gesamt } = props.lage.speicher
	if (typeof belegt !== 'number') {
		return ''
	}
	return gesamt ? t('komplettsicherung', '{used} of {total} used', { used: groesse(belegt), total: groesse(gesamt) }) : t('komplettsicherung', '{used} used', { used: groesse(belegt) })
})

function los(): Promise<boolean> {
	const f = props.lage.fuehrung
	return tun(async () => f ? weiterfuehrenFragen(f) : uebernehmen(await api('post', 'api/sicherung/starten')))
}
</script>
