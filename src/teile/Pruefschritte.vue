<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="ks-schritte">
		<li v-for="s in schritte" :key="s.schritt" :class="'ks-schritte__' + s.ergebnis">
			<NcIconSvgWrapper :path="s.ergebnis === 'gut' ? HAKEN : s.ergebnis === 'fehler' ? KREUZ : STRICH" :size="20" />
			<div>
				<span>{{ s.titel }}</span>
				<span class="hidden-visually">{{ wort(s) }}</span>
				<p v-if="s.text" class="ks-schritte__text">
					{{ s.text }}
				</p>
				<p v-if="s.server" class="ks-server">
					{{ t('komplettsicherung', 'Answer of the server: {text}', { text: s.server }) }}
				</p>
			</div>
		</li>
	</ul>
</template>

<script setup lang="ts">
import type { Pruefschritt } from '../typen.ts'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { HAKEN, KREUZ, STRICH } from '../icons.ts'
import { t } from '../l10n.ts'

defineProps<{ schritte: Pruefschritt[] }>()

function wort(s: Pruefschritt): string {
	switch (s.ergebnis) {
	case 'gut': return t('komplettsicherung', 'passed')
	case 'fehler': return t('komplettsicherung', 'failed')
	default: return t('komplettsicherung', 'not tested')
	}
}
</script>
