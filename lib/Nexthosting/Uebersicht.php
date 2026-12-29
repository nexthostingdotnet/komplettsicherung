<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;

/**
 * Alles über die Verbindung für die Oberfläche, ohne Geheimnisse. Zeiten sind Unix-Sekunden, Größen Bytes.
 *
 * @psalm-import-type Standdaten from Antworten
 * @psalm-import-type Schritte from Merker
 * @psalm-type Hinweis = array{code: string, art: 'info'|'warnung'|'fehler', text: string, adresse: string|null}
 * @psalm-api
 */
class Uebersicht {
	/** Nach so langer Zeit ohne Antwort ist der Stand einen Hinweis wert */
	private const VERALTET = 259200;

	public function __construct(
		private Merker $merker,
		private Kopplungen $kopplungen,
		private Uebernahme $uebernahme,
		private Basis $basis,
		private Fehlertexte $texte,
		private ITimeFactory $zeit,
		private IL10N $l,
	) {
	}

	/**
	 * @param string $nutzer wer fragt
	 * @param string $browser Geheimnis aus dem Cookie des Browsers, der fragt
	 * @return array<string, mixed> Aufbau siehe docs/NEXTHOSTING-komplettsicherung.md
	 */
	public function daten(string $nutzer = '', #[\SensitiveParameter] string $browser = ''): array {
		$v = $this->merker->verbindung();
		$w = $this->merker->wartend();
		$s = $this->merker->stand();
		$offen = $this->kopplungen->alle()[0] ?? null;
		$nochmal = $this->kopplungen->mitCode();
		$getrennt = $v !== null && ($s['fehler'] === NexthostingFehler::TOKEN_UNGUELTIG || ($s['daten']['status'] ?? '') === 'getrennt');
		return [
			'zustand' => match (true) {
				$w !== null => 'wartet',
				$v !== null => $getrennt ? 'getrennt' : 'verbunden',
				$offen !== null => 'unterwegs',
				default => 'aus',
			},
			'testserver' => $this->basis->test() ? $this->basis->adresse() : null,
			'unterwegs' => $offen === null ? null : ['adresse' => $offen['adresse'], 'seit' => $offen['seit'], 'nochmal_ab' => $nochmal === null ? null : $nochmal['nochmal_ab']],
			'wartet' => $w === null ? null : $this->wartet($w['verbindung']['zugang'], $w['gruende'], $w['schritte'], $w['verbindung']['konto']) + [
				'id' => $w['verbindung']['id'],
				'konto' => $w['verbindung']['konto'],
				'passwort' => !$this->uebernahme->klickReicht($w, $nutzer, $browser),
				'seit' => $w['verbindung']['seit'],
				'neuer_bereich' => $w['verbindung']['neuer_bereich'],
				'speicher' => $w['speicher'],
			],
			'verbindung' => $v === null ? null : [
				'seit' => $v['seit'],
				'konto' => $v['konto'],
				'bereich' => $v['zugang']['bereich'],
				'neuer_bereich' => $v['neuer_bereich'],
				'ziel_aktiv' => $this->uebernahme->aktiv($v['zugang']),
			],
			'stand' => $v === null || $s['daten'] === null ? null : ['abgerufen' => $s['abgerufen']] + $s['daten'],
			'hinweise' => $v === null ? [] : $this->hinweise($s['daten'], $s['fehler'], max($s['abgerufen'], $v['seit']), $this->uebernahme->aktiv($v['zugang'])),
			'ergebnis' => $this->ergebnis(),
			'texte' => ['unbekannt' => $this->texte->text(NexthostingFehler::UNBEKANNT)],
		];
	}

	/**
	 * @param array{endpunkt: string, region: string, pfad_stil: bool, bereich: string, schluessel_id: string} $zugang
	 * @param list<string> $gruende
	 * @param Schritte $schritte
	 * @return array{bereich: string, gruende: list<array{code: string, text: string}>, ersetzt_ziel: bool, schritte: Schritte}
	 */
	private function wartet(array $zugang, array $gruende, array $schritte, ?string $konto): array {
		$ersetzt = $this->uebernahme->anderesZiel($zugang);
		if ($ersetzt) {
			$gruende[] = NexthostingFehler::ANDERES_ZIEL;
		}
		if ($schritte !== []) {
			$gruende[] = NexthostingFehler::PRUEFUNG;
		}
		return [
			'bereich' => $zugang['bereich'],
			'gruende' => array_map(fn (string $g): array => ['code' => $g, 'text' => $this->texte->rueckfrage($g, $konto)], $gruende),
			'ersetzt_ziel' => $ersetzt,
			'schritte' => $schritte,
		];
	}

	/** @return array{code: string, text: string, zeit: int, nochmal_ab: int|null, technik: string, schritte: Schritte}|null */
	private function ergebnis(): ?array {
		$e = $this->merker->ergebnis();
		return $e === null ? null : ['code' => $e['code'], 'text' => $this->texte->text($e['code']), 'zeit' => $e['zeit'],
			'nochmal_ab' => $e['warten'] === null ? null : $e['zeit'] + $e['warten'], 'technik' => $e['technik'], 'schritte' => $e['schritte']];
	}

	/**
	 * @param Standdaten|null $d
	 * @return list<Hinweis>
	 */
	private function hinweise(?array $d, string $fehler, int $zuletzt, bool $aktiv): array {
		$aus = [];
		if ($fehler === NexthostingFehler::TOKEN_UNGUELTIG || $fehler === NexthostingFehler::UNLESBAR) {
			return [self::hinweis($fehler, 'fehler', $this->texte->text($fehler))];
		}
		if ($d !== null && $d['status'] === 'getrennt') {
			return [self::hinweis('getrennt', 'fehler', $this->texte->getrennt($d['grund']), $d['adressen']['verbindungen'])];
		}
		if (!$aktiv) {
			$aus[] = self::hinweis('ziel_nicht_aktiv', 'info', $this->l->t('Backups currently go to another storage, not to Nexthosting.'));
		}
		if ($d !== null) {
			$aus = [...$aus, ...$this->vertrag($d), ...$this->speicher($d)];
		}
		if ($fehler !== '' && $zuletzt < $this->zeit->getTime() - self::VERALTET) {
			$aus[] = self::hinweis('stand_veraltet', 'info', $this->l->t('nexthosting.net has not responded for a while. These figures may be out of date. Backups are not affected by this.'));
		}
		return $aus;
	}

	/**
	 * @param Standdaten $d
	 * @return list<Hinweis>
	 */
	private function vertrag(array $d): array {
		$aus = [];
		if ($d['vertrag'] === 'beendet') {
			$bis = Meldungen::aufbewahrtBis($d, $this->zeit->getTime());
			if ($bis !== null) {
				return [self::hinweis('beendet', 'fehler', $this->l->t('The storage contract has ended and the storage is locked. No backups are made there. Your existing backups are kept until %1$s and are then deleted for good. If you resume the storage before then, backups continue with all your data.', [(string)$this->l->l('date', Meldungen::tag($bis), ['width' => 'long'])]), $d['adressen']['fortsetzen'])];
			}
			return [self::hinweis('beendet', 'fehler', $this->l->t('The storage contract has ended. No backups are made any more. Choose another storage.'))];
		}
		if ($d['vertrag'] === 'gesperrt') {
			$aus[] = self::hinweis('gesperrt', 'fehler', $this->l->t('The storage is locked. No backups are made until it is unlocked.'), $d['adressen']['bezahlen']);
		}
		if ($d['zahlung_offen_seit'] !== null) {
			$tag = (string)$this->l->l('date', new \DateTime($d['zahlung_offen_seit']), ['width' => 'long']);
			$aus[] = self::hinweis('zahlung_offen', $d['vertrag'] === 'aktiv' ? 'warnung' : 'fehler', $this->l->t('An invoice has been unpaid since %1$s.', [$tag]), $d['adressen']['bezahlen']);
		}
		if ($d['endet_am'] !== null) {
			$aus[] = self::hinweis('endet', 'warnung', $this->l->t('The storage contract ends on %1$s. Choose another storage before then.', [(string)$this->l->l('date', Meldungen::tag($d['endet_am']), ['width' => 'long'])]));
		}
		return $aus;
	}

	/**
	 * @param Standdaten $d
	 * @return list<Hinweis>
	 */
	private function speicher(array $d): array {
		$aus = [];
		if ($d['bereich_vorhanden'] === false) {
			$aus[] = self::hinweis('bereich_geloescht', 'fehler', $this->l->t('The storage area of this Nextcloud was deleted at Nexthosting. Connect again to create a new one.'));
		} elseif ($d['schluessel_gueltig'] === false && $d['vertrag'] === 'aktiv') {
			$aus[] = self::hinweis('schluessel_ungueltig', 'fehler', $this->l->t('The access key is no longer valid. Renew it to continue with backups.'));
		}
		$stufe = Meldungen::stufe($d['speicher']['belegt'] ?? null, $d['speicher']['paket'] ?? null);
		if ($stufe !== '' && $d['vertrag'] === 'aktiv') {
			$aus[] = self::hinweis('platz', $stufe === '95' ? 'fehler' : 'warnung', $this->l->t('More than %1$s %% of the storage is used.', [$stufe]), $d['adressen']['vergroessern']);
		}
		return $aus;
	}

	/**
	 * @param 'info'|'warnung'|'fehler' $art
	 * @return Hinweis
	 */
	private static function hinweis(string $code, string $art, string $text, ?string $adresse = null): array {
		return ['code' => $code, 'art' => $art, 'text' => $text, 'adresse' => $adresse];
	}
}
