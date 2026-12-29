<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/** Fehler bei der Rückholung der ganzen Nextcloud. Trägt nur einen Code und eine unverfängliche Stelle, keine Inhalte. */
class GanzFehler extends \Exception {
	public const LAEUFT = 'rueckholung_laeuft';
	public const SICHERUNG_LAEUFT = 'rueckholung_sicherung_laeuft';
	public const OFFEN = 'rueckholung_offen';
	public const KEINE_OFFEN = 'rueckholung_keine_offen';
	public const UMGESCHALTET = 'rueckholung_schon_umgeschaltet';
	public const NICHT_VERBUNDEN = 'rueckholung_kein_speicher';
	/** Diese Kennung gibt es am Ziel nicht */
	public const KEIN_STAND = 'rueckholung_stand_unbekannt';
	public const STAND = 'rueckholung_stand_unbrauchbar';
	/** Dem Stand fehlt am Ziel etwas, und niemand hat zugestimmt, ihn trotzdem zu nehmen */
	public const SCHADEN = 'rueckholung_stand_beschaedigt';
	public const OHNE_DATENBANK = 'rueckholung_stand_ohne_datenbank';
	public const SERVER_AELTER = 'rueckholung_server_aelter';
	public const SERVER_ZU_NEU = 'rueckholung_server_zu_neu';
	public const APP_AELTER = 'rueckholung_app_aelter';
	public const PLATZ = 'rueckholung_platz';
	public const KONFIG_SCHREIBEN = 'rueckholung_konfig_nicht_schreibbar';
	public const KONFIG_INHALT = 'rueckholung_konfig_unlesbar';
	public const KONFIG_FEST = 'rueckholung_konfig_vorgegeben';
	public const DATENORDNER = 'rueckholung_datenordner';
	public const EINGEHAENGT = 'rueckholung_ordner_eingehaengt';
	public const DATEI = 'rueckholung_datei_schreiben';
	public const NAME = 'rueckholung_name_unzulaessig';
	public const PROTOKOLL = 'rueckholung_protokoll';
	public const NUR_CRON = 'rueckholung_nur_cron';

	public function __construct(
		string $code,
		private string $stelle = '',
	) {
		parent::__construct($code);
	}

	public function stelle(): string {
		return $this->stelle;
	}

	/** Nur eigene Kennungen: Fremde Meldungen können Namen, Pfade und Zugangsdaten nennen */
	public static function kennung(\Throwable $e): string {
		return $e instanceof self || $e instanceof DatenbankFehler || $e instanceof AblageFehler || $e instanceof ZielFehler ? $e->getMessage() : 'unerwartet';
	}
}
