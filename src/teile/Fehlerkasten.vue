<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard v-if="fehler" type="error" role="alert">
		<p>{{ fehler.message }}</p>
		<ul v-if="!amFeld && Object.keys(fehler.felder).length > 0" class="ks-punkte">
			<li v-for="(text, feld) in fehler.felder" :key="feld">
				{{ text }}
			</li>
		</ul>
		<p v-if="fehler.server" class="ks-server">
			{{ t('komplettsicherung', 'Answer of the server: {text}', { text: fehler.server }) }}
		</p>
	</NcNoteCard>
</template>

<script setup lang="ts">
import type { ApiFehler } from '../api.ts'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { t } from '../l10n.ts'

defineProps<{
	fehler: ApiFehler | null
	/** Die Meldungen stehen schon an den Feldern */
	amFeld?: boolean
}>()
</script>
