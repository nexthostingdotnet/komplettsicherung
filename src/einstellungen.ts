// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createApp } from 'vue'
import Einstellungen from './Einstellungen.vue'
import '@nextcloud/password-confirmation/style.css'
import './stil.css'

const ziel = document.getElementById('komplettsicherung-einstellungen')
if (ziel) {
	createApp(Einstellungen).mount(ziel)
}
