<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

/**
 * Prüft unsere eigenen Antworten wie jede andere Eingabe: Typen, Längen, erlaubte Werte und Adressen.
 *
 * @psalm-type Speicherplatz = array{paket: ?int, belegt: ?int, papierkorb: ?int, frei: ?int}
 * @psalm-type Standdaten = array{
 *     status: 'verbunden'|'getrennt',
 *     grund: string,
 *     konto: ?string,
 *     bereich_vorhanden: ?bool,
 *     schluessel_gueltig: ?bool,
 *     belegt: ?int,
 *     speicher: Speicherplatz|null,
 *     vertrag: 'aktiv'|'gesperrt'|'beendet'|null,
 *     endet_am: ?int,
 *     aufbewahrt_bis: ?int,
 *     zahlung_offen_seit: ?string,
 *     adressen: array{vergroessern: ?string, verbindungen: ?string, bezahlen: ?string, fortsetzen: ?string}
 * }
 * @psalm-api
 */
class Antworten {
	/** Gekürzte Mailadresse zum Anzeigen: nur sichtbare Zeichen, also keine Steuer-, Richtungs- oder Nullbreitenzeichen */
	private const KONTO = '/\A(?! )[\p{L}\p{M}\p{N}\p{P}\p{S} ]{1,120}(?<! )\z/u';
	private const GRUENDE = ['kunde', 'nextcloud', 'betreiber', 'ersetzt', 'speicher'];

	public function __construct(
		private Basis $basis,
	) {
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return array{kopplung: string, adresse: string}
	 * @throws NexthostingFehler
	 */
	public function anfrage(array $a): array {
		$kopplung = Feld::text($a, 'kopplung', '/\A[0-9a-f]{32}\z/');
		$adresse = $this->basis->link(Feld::text($a, 'adresse', '/\A[\x21-\x7e]{1,2048}\z/'));
		if ($kopplung === null || $adresse === null) {
			throw self::kaputt('anfrage');
		}
		return ['kopplung' => $kopplung, 'adresse' => $adresse];
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return array{token: string, neuer_bereich: bool, konto: ?string, zugang: Zugang, speicher: Speicherplatz|null}
	 * @throws NexthostingFehler
	 */
	public function abholen(#[\SensitiveParameter] array $a): array {
		$token = Feld::text($a, 'token', '/\Anhs_[A-Za-z0-9_-]{16,200}\z/');
		$neu = Feld::ja($a, 'neuer_bereich');
		if ($token === null || $neu === null) {
			throw self::kaputt('abholen');
		}
		return ['token' => $token, 'neuer_bereich' => $neu, 'konto' => Feld::text($a, 'konto', self::KONTO), 'zugang' => $this->zugang($a), 'speicher' => self::speicher($a)];
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @throws NexthostingFehler
	 */
	public function zugang(#[\SensitiveParameter] array $a): Zugang {
		$endpunkt = $this->basis->endpunkt(Feld::text($a, 'endpunkt'));
		$region = Feld::text($a, 'region', '/\A[A-Za-z0-9._-]{1,64}\z/');
		$pfadStil = Feld::ja($a, 'pfad_stil');
		$bereich = Feld::text($a, 'bereich', '/\A[A-Za-z0-9][A-Za-z0-9._-]{1,253}\z/');
		$schluesselId = Feld::text($a, 'access_key', '/\A[A-Za-z0-9._-]{1,128}\z/');
		$geheim = Feld::text($a, 'secret_key', '/\A[\x21-\x7e]{1,256}\z/');
		if ($endpunkt === null || $region === null || $pfadStil === null || $bereich === null || $schluesselId === null || $geheim === null) {
			throw self::kaputt('zugang');
		}
		return new Zugang($endpunkt, $region, $pfadStil, $bereich, $schluesselId, $geheim);
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return Standdaten
	 * @throws NexthostingFehler
	 */
	public function stand(array $a): array {
		$verbindung = Feld::liste($a, 'verbindung') ?? [];
		$vertrag = Feld::liste($a, 'vertrag') ?? [];
		$adressen = Feld::liste($a, 'adressen') ?? [];
		$status = $verbindung['status'] ?? null;
		$vertragStatus = Feld::text($vertrag, 'status', '/\A[a-z]{1,20}\z/');
		// Nach dem Trennen nennt der Shop den Vertrag nicht mehr
		$vertragStatus = $status === 'getrennt' && $vertragStatus === null ? null : match ($vertragStatus) {
			'aktiv', 'gesperrt', 'beendet' => $vertragStatus,
			default => throw self::kaputt('stand'),
		};
		if ($status !== 'verbunden' && $status !== 'getrennt') {
			throw self::kaputt('stand');
		}
		$grund = Feld::text($verbindung, 'grund', '/\A[a-z_]{1,40}\z/') ?? '';
		$tag = Feld::text($vertrag, 'zahlung_offen_seit', '/\A\d{4}-\d{2}-\d{2}\z/');
		return [
			'status' => $status,
			'grund' => $status === 'getrennt' && in_array($grund, self::GRUENDE, true) ? $grund : '',
			'konto' => Feld::text($verbindung, 'konto', self::KONTO),
			'bereich_vorhanden' => Feld::ja($verbindung, 'bereich_vorhanden'),
			'schluessel_gueltig' => Feld::ja($verbindung, 'schluessel_gueltig'),
			'belegt' => Feld::zahl($verbindung, 'belegt_bytes'),
			'speicher' => self::speicher($a),
			'vertrag' => $vertragStatus,
			'endet_am' => self::zeitpunkt(Feld::text($vertrag, 'endet_am')),
			// Nur nach dem Vertragsende von Bedeutung: So lange liegen die Sicherungen dort noch, gesperrt
			'aufbewahrt_bis' => $vertragStatus === 'beendet' ? self::zeitpunkt(Feld::text($vertrag, 'aufbewahrt_bis')) : null,
			'zahlung_offen_seit' => $tag !== null && self::tagGueltig($tag) ? $tag : null,
			'adressen' => [
				'vergroessern' => $this->basis->link(Feld::text($adressen, 'vergroessern', '/\A[\x21-\x7e]{1,2048}\z/')),
				'verbindungen' => $this->basis->link(Feld::text($adressen, 'verbindungen', '/\A[\x21-\x7e]{1,2048}\z/')),
				'bezahlen' => $this->basis->link(Feld::text($adressen, 'bezahlen', '/\A[\x21-\x7e]{1,2048}\z/')),
				'fortsetzen' => $this->basis->link(Feld::text($adressen, 'fortsetzen', '/\A[\x21-\x7e]{1,2048}\z/')),
			],
		];
	}

	/**
	 * @param array<array-key, mixed> $a
	 * @return Speicherplatz|null
	 */
	private static function speicher(array $a): ?array {
		$s = Feld::liste($a, 'speicher');
		return $s === null ? null : [
			'paket' => Feld::zahl($s, 'paket_bytes'),
			'belegt' => Feld::zahl($s, 'belegt_bytes'),
			'papierkorb' => Feld::zahl($s, 'papierkorb_bytes'),
			'frei' => Feld::zahl($s, 'frei_bytes'),
		];
	}

	private static function zeitpunkt(?string $text): ?int {
		if ($text === null || preg_match('/\A(\d{4}-\d{2}-\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/', $text, $t) !== 1 || !self::tagGueltig($t[1])) {
			return null;
		}
		$zeit = strtotime($text);
		return $zeit === false ? null : $zeit;
	}

	private static function tagGueltig(string $tag): bool {
		return checkdate((int)substr($tag, 5, 2), (int)substr($tag, 8, 2), (int)substr($tag, 0, 4));
	}

	private static function kaputt(string $wo): NexthostingFehler {
		return new NexthostingFehler(NexthostingFehler::INTERN, 300, 'antwort_' . $wo);
	}
}
