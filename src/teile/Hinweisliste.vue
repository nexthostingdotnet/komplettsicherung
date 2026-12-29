<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<ul class="ks-punkte ks-punkte--saetze">
		<li v-for="h in hinweise" :key="h.code">
			{{ h.text }} {{ h.rat }}
			<ul v-if="h.beispiele.length > 0" class="ks-beispiele" translate="no">
				<li v-for="b in h.beispiele" :key="b">
					{{ b }}
				</li>
			</ul>
		</li>
	</ul>
</template>

<script setup lang="ts">
import type { Hinweistext } from '../hinweise.ts'

defineProps<{ hinweise: Hinweistext[] }>()
</script>
