<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<section v-if="lage.fragen.length > 0">
			<Schluesselschritt />
		</section>

		<section aria-labelledby="ks-plan-titel">
			<h3 id="ks-plan-titel">
				{{ t('komplettsicherung', 'Schedule') }}
			</h3>
			<p v-if="lage.fuehrung">
				{{ t('komplettsicherung', 'The schedule is paused here as long as another server makes the backups. Password and recovery key can only be changed there.') }}
			</p>
			<Zeitplan :konfig="lage.konfig" :knopf="t('komplettsicherung', 'Save')" />
		</section>

		<section aria-labelledby="ks-passwort-titel">
			<h3 id="ks-passwort-titel">
				{{ t('komplettsicherung', 'Backup password') }}
			</h3>
			<p>
				{{ lage.passwort
					? t('komplettsicherung', 'A password is set. It opens the backup in addition to the recovery key.')
					: t('komplettsicherung', 'Optional: a password that also opens the backup, in case the recovery key is not at hand.') }}
			</p>
			<form class="ks-formular" novalidate @submit.prevent="passwortSetzen(neu)">
				<NcPasswordField v-model="neu"
					:label="lage.passwort ? t('komplettsicherung', 'New backup password') : t('komplettsicherung', 'Backup password')"
					:helper-text="t('komplettsicherung', 'At least 12 characters. Do not use the password of an account in this Nextcloud.')"
					:minlength="12"
					autocomplete="new-password" />
				<Fehlerkasten :fehler="passwortAktion.fehler.value" />
				<div class="ks-knoepfe">
					<NcButton type="submit" :disabled="passwortAktion.laeuft.value || gesperrt || neu.length < 12">
						{{ lage.passwort ? t('komplettsicherung', 'Change password') : t('komplettsicherung', 'Set password') }}
					</NcButton>
					<NcButton v-if="lage.passwort"
						variant="tertiary"
						:disabled="passwortAktion.laeuft.value || gesperrt"
						@click="entfernen">
						{{ t('komplettsicherung', 'Remove password') }}
					</NcButton>
					<span role="status">{{ passwortGut ? t('komplettsicherung', 'Saved') : '' }}</span>
				</div>
			</form>
		</section>

		<section v-if="lage.fragen.length === 0" aria-labelledby="ks-neu-titel">
			<h3 id="ks-neu-titel">
				{{ t('komplettsicherung', 'Recovery key') }}
			</h3>
			<p>{{ t('komplettsicherung', 'You saved and confirmed it. For security reasons it cannot be shown again. If you have lost it, create a new one. The old one then no longer works.') }}</p>
			<NcNoteCard type="info">
				{{ lage.schluessel_abgeflossen }}
			</NcNoteCard>
			<Fehlerkasten :fehler="fehler" />
			<div class="ks-knoepfe">
				<NcButton :disabled="laeuft || gesperrt" @click="schluesselNeu">
					{{ t('komplettsicherung', 'Create a new recovery key') }}
				</NcButton>
			</div>
		</section>
		<p v-if="beschaeftigt(lage)" class="ks-leise">
			{{ t('komplettsicherung', 'Password and recovery key cannot be changed while a backup or restore is running.') }}
		</p>
	</div>
</template>

<script setup lang="ts">
import type { Lage } from '../typen.ts'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import Fehlerkasten from '../teile/Fehlerkasten.vue'
import Schluesselschritt from '../teile/Schluesselschritt.vue'
import Zeitplan from '../teile/Zeitplan.vue'
import { mitPasswort } from '../api.ts'
import { fragen } from '../frage.ts'
import { t } from '../l10n.ts'
import { nutzeAktion, schluessel, uebernehmen } from '../lager.ts'
import { beschaeftigt } from '../logik.ts'

const props = defineProps<{ lage: Lage }>()

const { laeuft, fehler, tun } = nutzeAktion()
const passwortAktion = nutzeAktion()
const neu = ref('')
const passwortGut = ref(false)
/** Schlüssel und Passwort stehen in kopf.json, und die ändert nur, wer die Ablage führt */
const gesperrt = computed(() => beschaeftigt(props.lage) || props.lage.fuehrung !== null)

async function passwortSetzen(passwort: string | null): Promise<void> {
	passwortGut.value = false
	passwortGut.value = await passwortAktion.tun(() => mitPasswort(async (post) => {
		uebernehmen(await post<{ lage: Lage }>('api/schluessel/passwort', { passwort }))
		neu.value = ''
	}))
}

async function entfernen(): Promise<void> {
	if (await fragen(t('komplettsicherung', 'Remove the backup password?'), t('komplettsicherung', 'After that, only the recovery key opens the backup on another server.'), t('komplettsicherung', 'Remove password'))) {
		await passwortSetzen(null)
	}
}

async function schluesselNeu(): Promise<void> {
	if (await fragen(t('komplettsicherung', 'Create a new recovery key?'),
		[t('komplettsicherung', 'The old key stops working at once. Save the new one right away: no backups are made until you have confirmed it.'), props.lage.schluessel_abgeflossen],
		t('komplettsicherung', 'Create a new key'))) {
		await tun(async () => {
			const a = await mitPasswort((post) => post<{ schluessel: string, lage: Lage }>('api/schluessel/neu'))
			schluessel.value = a.schluessel
			uebernehmen(a)
		})
	}
}
</script>
