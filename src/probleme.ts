// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Was der Admin wissen oder tun muss, das Dringendste zuerst. Jeder Eintrag nennt den nächsten Schritt.
import type { Lage, NhStand } from './typen.ts'
import { adresse } from './adresse.ts'
import { dauer, groesse, wann, zahl } from './format.ts'
import { n, t } from './l10n.ts'
import { cronlage, fuehrtHier, letzterFehler, letzteSicherung, nhHinweise } from './logik.ts'

export interface Problem {
	code: string
	art: 'error' | 'warning' | 'info'
	/** Was los ist */
	text: string
	/** Was zu tun ist */
	rat: string
	/** Was die App selbst tut */
	folge?: string
	/** Verweis auf den nächsten Schritt; mit „/“ beginnend: Seite von Nextcloud, mit „http“: Kundenbereich von Nexthosting */
	weiter: { titel: string, adresse: string } | null
}

/** Länger hält ein beschädigter Stand das Löschen nicht auf (Unerreichbar::FRIST, mit etwas Luft für verschiedene Uhren) */
const FRIST = 15 * 86400

const RANG = { error: 0, warning: 1, info: 2 }

/** Was bei vollem Speicher hilft. Weniger aufbewahren nützt nur, wenn dann auch etwas weggeht */
function mehrPlatz(lage: Lage): string {
	const { tage, wochen, monate } = lage.konfig.aufbewahren
	const s = lage.pruefung.staende
	const bis = Math.max(0, ...(s?.gesperrt ?? []).map((x) => x.bis))
	if (lage.konfig.nur_anhaengen) {
		return t('komplettsicherung', 'Get more space. The app is set to remove nothing from this storage.')
	}
	if (s?.wenig_heile && s.beschaedigt > 0) {
		return t('komplettsicherung', 'Get more space. Data in the storage is damaged, so older backups may be kept and not make room.')
	}
	// Drei Stände bleiben immer
	if (s?.wenig_heile || lage.letzte_gute === 0 || (tage <= 3 && wochen === 0 && monate === 0) || bis > lage.jetzt + FRIST) {
		return t('komplettsicherung', 'Get more space.')
	}
	if (bis > lage.jetzt) {
		return t('komplettsicherung', 'Get more space or keep fewer backups. Until {date}, data of a damaged or missing backup is kept, so space may only become free after that.', { date: wann(bis, lage.jetzt) })
	}
	return t('komplettsicherung', 'Get more space or keep fewer backups.')
}

export function probleme(lage: Lage, nh: NhStand | null): Problem[] {
	const aus: Problem[] = []
	const dazu = (code: string, art: Problem['art'], text: string, rat = '', weiter: Problem['weiter'] = null, folge = '') => aus.push({ code, art, text, rat, weiter, folge })
	const speicher = { titel: t('komplettsicherung', 'Go to storage'), adresse: adresse('storage') }
	const holen = { titel: t('komplettsicherung', 'Go to restore'), adresse: adresse('restore') }

	if (lage.ganz.offen && !lage.ganz.arbeitet) {
		dazu('ganz_offen', 'error', t('komplettsicherung', 'A restore of the whole Nextcloud was interrupted.'), t('komplettsicherung', 'Continue or undo it. No backups are made until then.'), holen)
	}
	const cron = cronlage(lage)
	if (cron === 'still') {
		dazu('cron_still', 'error', lage.cron.zuletzt > 0
			? t('komplettsicherung', 'The background jobs of Nextcloud last ran {duration} ago. Backups need them.', { duration: dauer(lage.jetzt - lage.cron.zuletzt) })
			: t('komplettsicherung', 'The background jobs of Nextcloud have never run. Backups need them.'),
		t('komplettsicherung', 'Set up a cron job on the server that runs every 5 minutes.'), { titel: t('komplettsicherung', 'Open basic settings'), adresse: '/settings/admin' })
	}
	const fehler = letzterFehler(lage)
	const voll = fehler?.fehler === 'voll'
	const abgelehnt = fehler !== null && ['gesperrt', 'anmeldung', 'rechte'].includes(fehler.fehler ?? '')
	// Vertrag gesperrt oder beendet: Das ist der Grund, er steht mit dem nächsten Schritt in einem eigenen Kasten
	const zu = nh?.verbindung?.ziel_aktiv === true && nhHinweise(nh).some((h) => h.code === 'gesperrt' || h.code === 'beendet')
	const wiederOffen = fehler?.fehler === 'gesperrt' && nh?.zustand === 'verbunden' && nh.verbindung?.ziel_aktiv === true && nh.stand?.vertrag === 'aktiv' && nh.stand.abgerufen > (fehler.beendet ?? 0)
	// Führt eine andere Nextcloud die Sicherung, steht das schon ganz oben; nach dem Übernehmen ist es erledigt
	if (wiederOffen && fehler !== null) {
		dazu('lauf', 'warning', t('komplettsicherung', 'The last backup, {when}, failed because the storage was locked.', { when: wann(fehler.beendet ?? 0, lage.jetzt) }),
			lage.konfig.zeitplan_an ? t('komplettsicherung', 'The storage can be used again. The next backup runs by itself.') : t('komplettsicherung', 'The storage can be used again.'))
	} else if (fehler !== null && fehler.fehler !== 'anderer_server' && !(zu && abgelehnt)) {
		const rat = voll ? mehrPlatz(lage) : ''
		dazu('lauf', 'error', t('komplettsicherung', 'The last backup, {when}, failed: {reason}', { when: wann(fehler.beendet ?? 0, lage.jetzt), reason: fehler.fehler_text ?? '' }), rat,
			speicher)
	}
	for (const h of nhHinweise(nh)) {
		if (h.art !== 'info' && !(voll && h.code === 'platz') && (nh?.zustand === 'getrennt' || nh?.verbindung?.ziel_aktiv) && !(h.code === 'getrennt' && lage.fuehrung?.getrennt)) {
			dazu('nh_' + h.code, h.art === 'fehler' ? 'error' : 'warning', h.text, '',
				h.code === 'beendet' && h.adresse ? { titel: t('komplettsicherung', 'Resume the storage'), adresse: h.adresse } : speicher)
		}
	}
	if (nh?.wartet) {
		dazu('nh_wartet', 'warning', t('komplettsicherung', 'The storage from Nexthosting is ready, but you have not confirmed it yet.'), '', speicher)
	}
	if (lage.fragen.length > 0) {
		dazu('schluessel', 'error', t('komplettsicherung', 'The recovery key has not been confirmed yet. No backups are made until then.'), '', { titel: t('komplettsicherung', 'Confirm the key'), adresse: adresse('settings') })
	}
	const p = lage.pruefung
	const schaden = (p.auflistung?.fehlend ?? 0) + (p.auflistung?.falsch ?? 0) + (p.lesen?.fehler ?? 0) + (p.probe?.fehler ?? 0)
	const gesperrt = (p.staende?.gesperrt ?? []).filter((x) => x.bis > lage.jetzt && x.bis <= lage.jetzt + FRIST)
	const bis = (weg: boolean) => Math.max(0, ...gesperrt.filter((x) => x.weg === weg).map((x) => x.bis))
	const unlesbar = gesperrt.filter((x) => !x.weg).sort((a, b) => b.zeit - a.zeit)
	// Ein Schaden, ein Hinweis: was fehlt, welche Stände es trifft, bis wann noch etwas zu retten ist
	const befund = schaden > 0
		? n('komplettsicherung', 'The check found {count} missing or damaged item in the storage.', 'The check found {count} missing or damaged items in the storage.', schaden, { count: zahl(schaden) })
		// Beim Aufräumen aufgefallen: Die Prüfungen haben noch nichts gezählt
		: p.staende?.offen === true ? t('komplettsicherung', 'Data in the storage is missing or damaged. Which backups are affected is not clear yet.') : ''
	const ersatz = befund === '' ? '' : t('komplettsicherung', 'The next backup reads all files again and replaces what it can. Older backups may stay damaged in places.')
	if (unlesbar.length > 0) {
		// Zeitpunkte enthalten selbst Kommas
		const liste = unlesbar.slice(0, 3).map((x) => wann(x.zeit, lage.jetzt)).join('; ') + (unlesbar.length > 3 ? ' …' : '')
		const betroffen = n('komplettsicherung', 'Parts of {count} backup can no longer be read: {list}.', 'Parts of {count} backups can no longer be read: {list}.', unlesbar.length, { count: zahl(unlesbar.length), list: liste }).replace('….', '…')
		dazu(befund === '' ? 'unlesbar' : 'schaden', 'error', schaden > 0 ? befund + ' ' + betroffen : betroffen,
			t('komplettsicherung', 'Until {date}, nothing is removed from the storage. If it has a trash bin or keeps old versions, bring the damaged files back from there. After that, data that can no longer be found is removed.', { date: wann(bis(false), lage.jetzt) }), speicher, ersatz)
	} else if (befund !== '') {
		dazu('schaden', 'error', befund, ersatz, { titel: t('komplettsicherung', 'Open backups'), adresse: adresse('backups') })
	}
	if ((p.auflistung?.stand_fehlt ?? 0) > 0) {
		const z = p.auflistung?.stand_fehlt ?? 0
		dazu('stand_fehlt', 'error', n('komplettsicherung', '{count} backup has disappeared from the storage.', '{count} backups have disappeared from the storage.', z, { count: zahl(z) }),
			bis(true) > 0
				? t('komplettsicherung', 'Check who else has access to the storage. Until {date}, nothing is removed there, so that you can bring back what is missing.', { date: wann(bis(true), lage.jetzt) })
				: t('komplettsicherung', 'Check who else has access to the storage.'), speicher)
	}
	const letzte = letzteSicherung(lage)
	if (letzte !== null && letzte.ergebnis.vollstaendig !== true) {
		dazu('luecken', 'warning', t('komplettsicherung', 'The last backup is not complete.'), t('komplettsicherung', 'Some files or data could not be read. Everything else is backed up.'),
			letzte.ergebnis.stand ? { titel: t('komplettsicherung', 'See what is missing'), adresse: adresse('backups', letzte.ergebnis.stand) } : null)
	}
	for (const text of letzte?.hinweis_texte ?? []) {
		dazu('hinweis', 'warning', text)
	}
	const { belegt, gesamt } = lage.speicher
	// Ist die letzte Sicherung daran gescheitert, steht dort schon, was hilft
	if (!voll && belegt && gesamt && belegt / gesamt >= 0.9 && !aus.some((x) => x.code === 'nh_platz')) {
		dazu('platz', 'warning', t('komplettsicherung', 'The storage is almost full: {used} of {total} used.', { used: groesse(belegt), total: groesse(gesamt) }), mehrPlatz(lage), speicher)
	}
	for (const h of lage.ziel?.hinweise ?? []) {
		dazu('ziel_' + h.code, 'info', h.text)
	}
	if (lage.ganz.zustand === 'fertig') {
		dazu('sicherheitskopie', 'info', t('komplettsicherung', 'This Nextcloud was restored. The state before that still takes up space.'), t('komplettsicherung', 'Undo the restore or delete the safety copy.'), holen)
	}
	if (!fuehrtHier(lage)) {
		// Hier entsteht keine Sicherung, bis der Admin sie übernimmt; das steht schon ganz oben
	} else if (!lage.konfig.zeitplan_an) {
		dazu('zeitplan', 'warning', t('komplettsicherung', 'Automatic backups are turned off.'), '', { titel: t('komplettsicherung', 'Turn on'), adresse: adresse('settings') })
	} else if (cron === 'besuch') {
		dazu('cron_besuch', 'info', t('komplettsicherung', 'Nextcloud only does background work while someone uses it. Backups can start late and take long.'), t('komplettsicherung', 'A cron job on the server is more reliable.'), { titel: t('komplettsicherung', 'Open basic settings'), adresse: '/settings/admin' })
	}
	if (lage.verschluesselung) {
		dazu('verschluesselung', 'info', t('komplettsicherung', 'Server-side encryption is turned on. The backup can be used for a full restore, but not for single files.'))
	}
	return aus.sort((a, b) => RANG[a.art] - RANG[b.art])
}
