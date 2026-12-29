<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="ks-schluessel" aria-labelledby="ks-schluessel-titel">
		<h3 id="ks-schluessel-titel" ref="kopf" tabindex="-1">
			{{ zeigen ? t('komplettsicherung', 'Save your recovery key') : t('komplettsicherung', 'Confirm your recovery key') }}
		</h3>

		<template v-if="zeigen">
			<p>{{ t('komplettsicherung', 'With this key you can open your backup on any server, even if this one is gone. Without it, nobody can open the backup.') }}</p>
			<ol class="ks-gruppen" :aria-label="t('komplettsicherung', 'Recovery key')" translate="no">
				<li v-for="(g, i) in gruppen" :key="i">
					<span class="ks-gruppen__nr" aria-hidden="true">{{ i + 1 }}</span>{{ g }}
				</li>
			</ol>
			<div class="ks-knoepfe">
				<NcButton :variant="gesichert ? 'secondary' : 'primary'" @click="herunterladen">
					<template #icon>
						<NcIconSvgWrapper :path="LADEN" />
					</template>
					{{ t('komplettsicherung', 'Download') }}
				</NcButton>
				<NcButton @click="drucken">
					<template #icon>
						<NcIconSvgWrapper :path="DRUCKEN" />
					</template>
					{{ t('komplettsicherung', 'Print') }}
				</NcButton>
				<NcButton v-if="kannKopieren" @click="kopieren">
					<template #icon>
						<NcIconSvgWrapper :path="kopiert ? HAKEN : KOPIEREN" />
					</template>
					{{ kopiert ? t('komplettsicherung', 'Copied') : t('komplettsicherung', 'Copy') }}
				</NcButton>
			</div>
			<p class="ks-hinweis">
				{{ t('komplettsicherung', 'Keep it outside this Nextcloud, for example printed in a safe or in a password manager. It is shown only now.') }}
			</p>
			<div class="ks-knoepfe ks-knoepfe--weiter">
				<NcButton :variant="gesichert ? 'primary' : 'secondary'" @click="weiter">
					{{ t('komplettsicherung', 'I have saved the key') }}
				</NcButton>
			</div>
		</template>

		<form v-else
			class="ks-formular"
			novalidate
			@submit.prevent="bestaetigen">
			<p>{{ t('komplettsicherung', 'Look at the copy you saved and enter these two groups. This makes sure that you can really find it.') }}</p>
			<div class="ks-gruppenfelder">
				<NcTextField v-for="nr in fragen"
					:key="nr"
					v-model="antworten[nr]"
					:label="t('komplettsicherung', 'Group {number} of 8', { number: nr })"
					:error="falsch"
					maxlength="7"
					autocomplete="off"
					autocapitalize="characters"
					spellcheck="false" />
			</div>
			<NcNoteCard v-if="falsch" type="error" role="alert">
				{{ t('komplettsicherung', 'These groups do not match the key. Check that you are using the newest key and the right groups.') }}
			</NcNoteCard>
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton type="submit" variant="primary" :disabled="laeuft || fragen.some((nr) => gruppe(antworten[nr] ?? '').length !== 5)">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon />
					</template>
					{{ t('komplettsicherung', 'Confirm') }}
				</NcButton>
				<NcButton v-if="schluessel" variant="tertiary" @click="zeigen = true">
					{{ t('komplettsicherung', 'Show the key again') }}
				</NcButton>
				<NcButton v-if="!schluessel || falsch"
					variant="tertiary"
					:disabled="laeuft"
					@click="neu">
					{{ t('komplettsicherung', 'I do not have it. Create a new key') }}
				</NcButton>
			</div>
		</form>

		<Teleport to="body">
			<div v-if="schluessel" class="ks-druck">
				<h1>{{ t('komplettsicherung', 'Recovery key for the backup of {name}', { name: cloud }) }}</h1>
				<p class="ks-druck__schluessel">
					{{ schluessel }}
				</p>
				<p v-for="z in zettel" :key="z">
					{{ z }}
				</p>
			</div>
		</Teleport>
	</section>
</template>

<script setup lang="ts">
import type { Lage } from '../typen.ts'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import Fehlerkasten from './Fehlerkasten.vue'
import { api, mitPasswort } from '../api.ts'
import { datum } from '../format.ts'
import { DRUCKEN, HAKEN, KOPIEREN, LADEN } from '../icons.ts'
import { t } from '../l10n.ts'
import { lager, nutzeAktion, schluessel, speichername, uebernehmen } from '../lager.ts'
import { gruppe } from '../logik.ts'

const { laeuft, fehler, tun } = nutzeAktion()
const zeigen = ref(schluessel.value !== '')
const antworten = reactive<Record<number, string>>({})
const falsch = ref(false)
const kopiert = ref(false)
/** schon einmal heruntergeladen, gedruckt oder kopiert: Dann ist „weiter“ der nächste Schritt */
const gesichert = ref(false)
const kopf = ref<HTMLElement | null>(null)
// Zwischenablage gibt es nur über https oder auf localhost
const kannKopieren = window.isSecureContext && 'clipboard' in navigator
const cloud = window.location.host

const gruppen = computed(() => schluessel.value.split('-'))
const fragen = computed(() => lager.lage?.fragen ?? [])
const zettel = computed(() => [
	t('komplettsicherung', 'Nextcloud: {address}', { address: window.location.origin }),
	t('komplettsicherung', 'Storage: {name}', { name: speichername() }),
	t('komplettsicherung', 'Created on {date}. It replaces all earlier recovery keys of this backup.', { date: datum(Date.now() / 1000) }),
	t('komplettsicherung', 'To restore on a new server: install Nextcloud and the app “Complete Backup”, connect the same storage and enter this key.'),
	t('komplettsicherung', 'Anyone who has this key and access to the storage can read the whole backup.'),
])

watch(zeigen, async () => {
	await nextTick()
	kopf.value?.focus()
})

function warnen(e: BeforeUnloadEvent): void {
	if (schluessel.value !== '') {
		e.preventDefault()
	}
}
onMounted(() => window.addEventListener('beforeunload', warnen))
onBeforeUnmount(() => {
	window.removeEventListener('beforeunload', warnen)
	document.body.classList.remove('ks-druckt')
})

function herunterladen(): void {
	const text = [t('komplettsicherung', 'Recovery key for the backup of {name}', { name: cloud }), '', schluessel.value, '', ...zettel.value, ''].join('\r\n')
	const a = document.createElement('a')
	a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }))
	a.download = 'nextcloud-recovery-key-' + window.location.hostname.replace(/[^\w.-]/g, '-') + '.txt'
	a.click()
	gesichert.value = true
	setTimeout(() => URL.revokeObjectURL(a.href), 1000)
}

function drucken(): void {
	document.body.classList.add('ks-druckt')
	window.addEventListener('afterprint', () => document.body.classList.remove('ks-druckt'), { once: true })
	window.print()
	gesichert.value = true
}

async function kopieren(): Promise<void> {
	try {
		await navigator.clipboard.writeText(schluessel.value)
		kopiert.value = true
		gesichert.value = true
		setTimeout(() => {
			kopiert.value = false
		}, 3000)
	} catch {
		// Ohne Erlaubnis bleibt der Schlüssel zum Markieren sichtbar
	}
}

function weiter(): void {
	falsch.value = false
	zeigen.value = false
}

function bestaetigen(): Promise<boolean> {
	falsch.value = false
	return tun(async () => {
		const a = await api<{ richtig: boolean, lage: Lage }>('post', 'api/schluessel/bestaetigen', { gruppen: Object.fromEntries(fragen.value.map((nr) => [nr, gruppe(antworten[nr] ?? '')])) })
		falsch.value = !a.richtig
		if (a.richtig) {
			schluessel.value = ''
			uebernehmen(a)
		}
	})
}

function neu(): Promise<boolean> {
	return tun(async () => {
		const a = await mitPasswort((post) => post<{ schluessel: string, lage: Lage }>('api/schluessel/neu'))
		schluessel.value = a.schluessel
		uebernehmen(a)
		falsch.value = false
		for (const nr of Object.keys(antworten)) {
			antworten[Number(nr)] = ''
		}
		zeigen.value = true
	})
}
</script>
