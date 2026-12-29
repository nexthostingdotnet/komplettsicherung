// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Antworten der App, wie lib/Oberflaeche/Lage.php, lib/Controller und docs/NEXTHOSTING-komplettsicherung.md sie beschreiben.

export interface Hinweis {
	code: string
	zahl: number
	beispiele: string[]
}

export interface Zaehler {
	dateien?: number
	ordner?: number
	bytes?: number
	gelesen?: number
	gelesen_bytes?: number
	unveraendert?: number
}

export interface Ergebnis {
	stand?: string
	vollstaendig?: boolean
	neu_bytes?: number
	luecken?: number
	zaehler?: Zaehler
	/** bei Rückholungen; bei Sicherungen stehen hier nur Codes */
	hinweise?: Hinweis[] | string[]
	wohin?: 'neu' | 'ort'
	ordner?: Record<string, string>
}

export interface Lauf {
	id: number
	aufgabe: 'sichern' | 'holen'
	ausloeser: 'hand' | 'zeitplan' | 'occ'
	zustand: string
	begonnen: number
	geaendert: number
	beendet: number | null
	naechster: number
	abbruch: boolean
	fehler: string | null
	fehler_text: string | null
	hinweis_texte: string[]
	stand_name: string | null
	ergebnis: Ergebnis
}

export interface Zielstand {
	art: string
	titel: string
	werte: Record<string, string | number | boolean>
	gesetzt: Record<string, boolean>
	fingerabdruck: string
	hinweise: { code: string, text: string }[]
}

export interface Ganz {
	wartet: boolean
	auftrag: string
	arbeitet: boolean
	offen: boolean
	zustand: string
	schritt_text: string | null
	stand: string
	fortschritt?: { dateien?: number, bytes?: number, tabellen?: number, gesamt?: number }
	fehler: string
	fehler_text: string | null
	luecken: number
	/** Datei auf dem Server mit den Namen dazu, leer = keine Lücken */
	liste: string
	/** Ordner auf dem Server mit Dateien aus der Zeit nach einer zurückgenommenen Rückholung; leer = keiner */
	rest: string
	/** wieder gültige Anmeldungen aus der Sicherung; bei „abgemeldet“ wurden sie verworfen */
	sitzungen: number
	abgemeldet: boolean
	/** nach einer Rückholung: wie es mit den Sicherungen weitergeht; leer = nichts mehr zu sagen */
	danach: string
	/** Was die Datenbank dieses Servers nicht genau so speichern kann, fertige Sätze */
	hinweise: string[]
}

export interface Konfig {
	zeitplan_an: boolean
	uhrzeit: string
	zeitzone: string
	aufbewahren: { tage: number, wochen: number, monate: number }
	nur_anhaengen: boolean
}

/** Was sich an den Einstellungen ändern lässt; Fehlendes bleibt, wie es ist */
export interface Einstellungen {
	zeitplan_an?: boolean
	uhrzeit?: string
	aufbewahren_tage?: number
	aufbewahren_wochen?: number
	aufbewahren_monate?: number
	nur_anhaengen?: boolean
}

export interface Lage {
	jetzt: number
	ziel: Zielstand | null
	eingerichtet: boolean
	passt: boolean
	fragen: number[]
	fertig: boolean
	passwort: boolean
	hindernis: { code: string, text: string } | null
	konfig: Konfig
	cron: { modus: string, zuletzt: number }
	laeufe: Lauf[]
	offen: Lauf | null
	arbeitet: boolean
	fortschritt: { zaehler?: Zaehler, neu_bytes?: number } | null
	naechster: number | null
	letzte_gute: number
	/** Beginn der jetzigen Ablage; frühere Läufe gingen in einen anderen Speicher */
	speicher_seit: number
	pruefung: {
		auflistung?: { zeit: number, packs: number, fehlend: number, falsch: number, fremd: number, stand_fehlt: number }
		lesen?: { zeit: number, packs: number, fehler: number }
		probe?: { zeit: number, dateien: number, verglichen: number, fehler: number }
		staende?: {
			/** so vielen Ständen fehlt etwas */
			beschaedigt: number
			/** es fehlt etwas, aber noch ist nicht klar, wem */
			offen: boolean
			/** es gibt keine drei heilen: dann geht kein Stand weg, auch nicht nach den Regeln */
			wenig_heile: boolean
			/** wegen dieser Stände wird bis dahin nichts gelöscht; weg = verschwunden, sonst teilweise nicht lesbar */
			gesperrt: { id: string, zeit: number, bis: number, weg: boolean }[]
		}
	}
	speicher: { zeit?: number, belegt?: number | null, gesamt?: number | null }
	verschluesselung: boolean
	ganz: Ganz
	/** Satz des Servers: Was tun, wenn jemand anderes den alten Schlüssel hat */
	schluessel_abgeflossen: string
	befehl: { nutzer: string, wurzel: string, rettung: string }
	/** Eine andere Nextcloud sichert in diese Ablage, diese hier darf nur lesen; null = diese hier sichert */
	fuehrung: {
		/** Der Zugang bei Nexthosting gilt hier nicht mehr: erst neu verbinden, dann übernehmen */
		getrennt: boolean
		text: string
		/** was es für die andere heißt, hier nur zu lesen */
		ansehen: string
		/** was eine Übernahme bedeutet */
		folgen: string
		/** wen „text“ und „folgen“ meinen; geht mit der Übernahme zurück, damit sie nur ihm gilt */
		besitzstand: string
	} | null
}

export type Fuehrung = NonNullable<Lage['fuehrung']>

export interface Pruefschritt {
	schritt: string
	titel: string
	ergebnis: 'gut' | 'fehler' | 'ausgelassen'
	code: string
	text: string
	server: string
}

export interface Fund {
	angelegt: number
	passwort: boolean
}

export interface Feld {
	name: string
	typ: 'text' | 'adresse' | 'zahl' | 'geheim' | 'geheim_mehrzeilig' | 'schalter' | 'auswahl' | 'host_schluessel'
	titel: string
	hinweis: string
	pflicht: boolean
	vorgabe: string | number | boolean
	optionen: { wert: string, titel: string }[]
	nur_wenn: { feld: string, wert: string } | null
}

export interface Art {
	art: string
	titel: string
	beschreibung: string
	verfuegbar: boolean
	grund: string
	felder: Feld[]
	/** ändert sich eines dieser Felder, gilt ein gespeichertes Passwort nicht mehr */
	bindung: string[]
}

export interface Stand {
	id: string
	zeit: number
	beendet: number
	lesbar: boolean
	zukunft: boolean
	vollstaendig: boolean
	/** Seit der letzten Prüfung fehlen am Ziel Daten dieses Stands */
	beschaedigt: boolean
	/** Am Ziel fehlt etwas, und noch ist nicht nachgesehen, ob es diesen Stand trifft */
	ungeklaert: boolean
	db_genau: boolean
	ausloeser: string
	/** von einem anderen Server, auch von dem, aus dem diese Nextcloud zurückgeholt wurde */
	fremd: boolean
	nextcloud_version: string
	zaehler: Zaehler
	luecken: number
	hinweise: Hinweis[]
}

export interface Eintrag {
	name: string
	pfad: string
	art: 'datei' | 'ordner' | 'link'
	groesse: number
	mtime: number
	zahl: number
	konto: string | null
}

export interface Vorschau {
	stand: string
	zeit: number
	/** Sekunden */
	alter: number
	neuester: { id: string, zeit: number, alter: number } | null
	/** Stände, die neuer sind als der neueste lesbare, sich aber nicht lesen lassen */
	neuere_unlesbar: number
	sitzungen: number
	version: string
	server: string
	tabellen: number
	zeilen: number
	groesse: number
	platz_noetig: number
	platz_frei: number
	andere_datenbank: boolean
	upgrade: boolean
	genau: boolean
	vollstaendig: boolean
	/** Zurückholen geht dann nur mit ausdrücklicher Zustimmung */
	beschaedigt: boolean
	/** Am Ziel fehlt etwas; ob es diesen Stand trifft, prüft die Rückholung vor dem ersten Eingriff */
	ungeklaert: boolean
	ausgelassen: string[]
	probleme: { code: string, text: string }[]
}

export interface NhHinweis {
	code: string
	art: 'info' | 'warnung' | 'fehler'
	text: string
	adresse: string | null
}

export interface NhStand {
	zustand: 'aus' | 'unterwegs' | 'wartet' | 'verbunden' | 'getrennt'
	testserver: string | null
	unterwegs: { adresse: string, seit: number, nochmal_ab: number | null } | null
	wartet: {
		id: string
		konto: string | null
		passwort: boolean
		bereich: string
		gruende: { code: string, text: string }[]
		ersetzt_ziel: boolean
		schritte: Pruefschritt[]
		seit: number
		neuer_bereich: boolean
	} | null
	verbindung: { seit: number, konto: string | null, bereich: string, neuer_bereich: boolean, ziel_aktiv: boolean } | null
	/** Nach dem Trennen nennt Nexthosting nur noch Zustand und Grund: Alles, was hier null sein darf, ist es dann auch. */
	stand: {
		abgerufen: number
		status: string
		grund: string | null
		konto: string | null
		belegt: number | null
		speicher: { paket: number | null, belegt: number | null, papierkorb: number | null, frei: number | null } | null
		vertrag: 'aktiv' | 'gesperrt' | 'beendet' | null
		endet_am: number | null
		/** Nach dem Vertragsende: So lange hebt Nexthosting die Sicherungen gesperrt auf. null = nicht bekannt, dann keine Frist nennen */
		aufbewahrt_bis: number | null
		zahlung_offen_seit: string | null
		adressen: { vergroessern?: string | null, verbindungen?: string | null, bezahlen?: string | null, fortsetzen?: string | null }
	} | null
	hinweise: NhHinweis[]
	ergebnis: { code: string, text: string, zeit: number, nochmal_ab: number | null, technik: string, schritte: Pruefschritt[] } | null
	texte: { unbekannt: string }
}
