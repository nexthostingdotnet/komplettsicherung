<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\IL10N;

/**
 * Codes aus NexthostingFehler und Ergebnisse von Aktionen als Satz für den Admin.
 *
 * @psalm-api
 */
class Fehlertexte {
	public function __construct(
		private IL10N $l,
	) {
	}

	public function text(string $code): string {
		return match ($code) {
			NexthostingFehler::AUSGESCHALTET => $this->l->t('Connecting to Nexthosting is not possible at the moment. Try again later.'),
			NexthostingFehler::ZU_OFT => $this->l->t('Too many attempts. Wait a few minutes and try again.'),
			NexthostingFehler::RUECKADRESSE => $this->l->t('Nexthosting cannot send you back to the address of this Nextcloud. Open your Nextcloud with https:// and try again.'),
			NexthostingFehler::EINGABE => $this->l->t('Nexthosting did not accept the request. Update the app and try again.'),
			NexthostingFehler::KOPPLUNG_UNBEKANNT, NexthostingFehler::CODE_UNGUELTIG, NexthostingFehler::PRUEFWERT_FALSCH => $this->l->t('This connection attempt is no longer valid. Start again.'),
			NexthostingFehler::CODE_ABGELAUFEN => $this->l->t('Too much time passed after you agreed. Open the page at Nexthosting once more and agree again.'),
			NexthostingFehler::CODE_BENUTZT => $this->l->t('This connection attempt was already used, but the credentials did not arrive here. Connect again. You can remove the leftover entry in the customer area.'),
			NexthostingFehler::KEIN_SPEICHER => $this->l->t('There is no active storage in your customer account yet. Continue at Nexthosting.'),
			NexthostingFehler::GESPERRT => $this->l->t('Your storage at Nexthosting is locked. Check whether an invoice is unpaid.'),
			NexthostingFehler::ZU_VIELE_BEREICHE => $this->l->t('Your storage has reached the maximum number of areas. Delete an old one in the customer area, then continue at Nexthosting.'),
			NexthostingFehler::BEREICH_UNBEKANNT => $this->l->t('The selected backup no longer exists at Nexthosting. Connect again.'),
			NexthostingFehler::SPEICHER_NICHT_ERREICHBAR => $this->l->t('The storage at Nexthosting is not responding at the moment. Try again shortly.'),
			NexthostingFehler::SPEICHER_FEHLER => $this->l->t('Nexthosting could not set up access to the storage. Connect again.'),
			NexthostingFehler::TOKEN_UNGUELTIG => $this->l->t('Nexthosting does not know this connection any more. Connect again.'),
			NexthostingFehler::GETRENNT => $this->l->t('This connection has ended. Connect again.'),
			NexthostingFehler::NICHT_ERREICHBAR => $this->l->t('nexthosting.net cannot be reached. Check whether this server can open connections to the internet, then try again.'),
			NexthostingFehler::LAEUFT => $this->l->t('Another action on this connection is still running. Try again shortly.'),
			NexthostingFehler::BELEGT => $this->l->t('Another backup or restore is already running.'),
			NexthostingFehler::WARTEN => $this->l->t('Wait a moment before the next attempt.'),
			NexthostingFehler::UNBEKANNT => $this->l->t('There is no matching connection attempt on this Nextcloud. Start again.'),
			NexthostingFehler::NICHT_VERBUNDEN => $this->l->t('This Nextcloud is not connected to Nexthosting.'),
			NexthostingFehler::ANDERES_ZIEL => $this->l->t('Another storage is already set up. Confirm that the storage from Nexthosting should replace it. The backups there are kept.'),
			NexthostingFehler::PRUEFUNG => $this->l->t('Connected, but the storage did not pass the test. It is not used yet. Try again shortly.'),
			NexthostingFehler::PASSWORT => $this->l->t('Enter your password to confirm this connection.'),
			NexthostingFehler::GEAENDERT => $this->l->t('Something changed in the meantime. Check the customer account once more before you confirm.'),
			NexthostingFehler::UNLESBAR => $this->l->t('The stored credentials can no longer be read on this server. Connect again.'),
			'verbunden' => $this->l->t('Connected to Nexthosting.'),
			'bestaetigen' => $this->l->t('Almost connected. Confirm that this storage should be used.'),
			'erneuert' => $this->l->t('The access key was renewed.'),
			'abgemeldet' => $this->l->t('Disconnected. Your backups and your contract at Nexthosting are kept.'),
			'abgemeldet_beendet' => $this->l->t('Disconnected. Your contract at Nexthosting has already ended.'),
			'nur_hier_beendet' => $this->l->t('Disconnected on this Nextcloud. nexthosting.net did not respond, so remove the connection in the customer area as well.'),
			'nur_hier_getrennt' => $this->l->t('Disconnected on this Nextcloud. nexthosting.net did not respond, so remove the connection in the customer area as well. Your backups and your contract at Nexthosting are kept.'),
			default => $this->l->t('Something went wrong at Nexthosting. Try again later.'),
		};
	}

	/** Warum der Admin wartende Zugangsdaten erst bestätigen muss */
	public function rueckfrage(string $grund, ?string $konto): string {
		return match ($grund) {
			'konto' => $this->l->t('Connected to the customer account %1$s. Is this your account?', [$konto ?? '']),
			'konto_fehlt' => $this->l->t('Nexthosting did not say which customer account this storage belongs to. Confirm only if you or a colleague just agreed to this connection at Nexthosting.'),
			'anderer_browser' => $this->l->t('The connection was started in another browser or on another device. Confirm only if you or a colleague started it.'),
			'anderer_nutzer' => $this->l->t('The connection was started by another administrator. Confirm only if you know about it.'),
			default => $this->text($grund),
		};
	}

	/** Warum eine Verbindung beendet ist */
	public function getrennt(string $grund): string {
		return match ($grund) {
			'kunde' => $this->l->t('The connection was ended in the customer area at Nexthosting.'),
			'betreiber' => $this->l->t('Nexthosting has ended the connection.'),
			'ersetzt' => $this->l->t('Another Nextcloud has taken over this backup.'),
			'speicher' => $this->l->t('The storage area or the access key for this backup no longer exists at Nexthosting.'),
			default => $this->l->t('The connection to Nexthosting has ended.'),
		};
	}
}
