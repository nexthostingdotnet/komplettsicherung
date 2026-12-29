// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Musterdaten für die Tests: eine fertig eingerichtete App, der jeder Test nur das gibt, worum es ihm geht.
import type { Lage, Lauf, NhStand, Stand } from '../typen.ts'

/** 23. Dezember 2026, 12 Uhr nach der Uhr des Rechners, damit „heute“ überall heute ist */
export const JETZT = new Date(2026, 11, 23, 12, 0, 0).getTime() / 1000
export const STUNDE = 3600
export const TAG = 86400

export function lauf(mehr: Partial<Lauf> = {}): Lauf {
	return {
		id: 1,
		aufgabe: 'sichern',
		ausloeser: 'zeitplan',
		zustand: 'fertig',
		begonnen: JETZT - 2 * STUNDE,
		geaendert: JETZT - STUNDE,
		beendet: JETZT - STUNDE,
		naechster: 0,
		abbruch: false,
		fehler: null,
		fehler_text: null,
		hinweis_texte: [],
		stand_name: null,
		ergebnis: { stand: 's1', vollstaendig: true },
		...mehr,
	}
}

export function lage(mehr: Partial<Lage> = {}): Lage {
	return {
		jetzt: JETZT,
		ziel: { art: 'ordner', titel: 'Folder on this server', werte: { pfad: '/mnt/x' }, gesetzt: {}, fingerabdruck: '', hinweise: [] },
		eingerichtet: true,
		passt: true,
		fragen: [],
		fertig: true,
		passwort: false,
		hindernis: null,
		konfig: { zeitplan_an: true, uhrzeit: '02:00', zeitzone: 'Europe/Berlin', aufbewahren: { tage: 7, wochen: 4, monate: 6 }, nur_anhaengen: false },
		cron: { modus: 'cron', zuletzt: JETZT - 60 },
		laeufe: [lauf()],
		offen: null,
		arbeitet: false,
		fortschritt: null,
		naechster: JETZT + 14 * STUNDE,
		letzte_gute: JETZT - STUNDE,
		speicher_seit: 0,
		pruefung: {},
		speicher: {},
		verschluesselung: false,
		ganz: { wartet: false, auftrag: '', arbeitet: false, offen: false, zustand: '', schritt_text: null, stand: '', fehler: '', fehler_text: null, luecken: 0, liste: '', rest: '', sitzungen: 0, abgemeldet: false, danach: '', hinweise: [] },
		fuehrung: null,
		schluessel_abgeflossen: 'A new key does not help.',
		befehl: { nutzer: 'www-data', wurzel: '/var/www/nextcloud', rettung: '/var/www/nextcloud/custom_apps/komplettsicherung/rettung.php' },
		...mehr,
	}
}

export function nh(mehr: Partial<NhStand> = {}): NhStand {
	return { zustand: 'aus', testserver: null, unterwegs: null, wartet: null, verbindung: null, stand: null, hinweise: [], ergebnis: null, texte: { unbekannt: 'Unknown' }, ...mehr }
}

export function stand(mehr: Partial<Stand> = {}): Stand {
	return {
		id: 's1', zeit: JETZT, beendet: JETZT, lesbar: true, zukunft: false, vollstaendig: true, beschaedigt: false, ungeklaert: false, db_genau: true, ausloeser: 'zeitplan', fremd: false, nextcloud_version: '35.0.3.2', zaehler: {}, luecken: 0, hinweise: [], ...mehr,
	}
}
