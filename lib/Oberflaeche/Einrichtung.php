<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Krypto\Notfallschluessel;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Security\ICrypto;

/**
 * Wie weit der geführte erste Start ist. Alles liegt auf dem Server, damit ein anderer Browser an derselben Stelle weitermacht.
 *
 * Der Kern fragt eine Gruppe des Notfallschlüssels ab; die zweite merkt sich diese Klasse.
 */
class Einrichtung {
	private const FERTIG = 'einrichtung_fertig';
	private const ZIEL = 'einrichtung_ziel';
	private const FRAGE = 'einrichtung_frage';
	private const SEIT = 'einrichtung_speicher_seit';
	/** Felder, die bestimmen, wo die Sicherungen liegen. Neue Zugangsdaten für denselben Ort ändern nichts. */
	private const ORT = ['endpunkt', 'bucket', 'adresse', 'server', 'port', 'freigabe', 'ordner', 'pfad'];

	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
		private ZielFabrik $ziele,
		private AblageDienst $dienst,
		private ITimeFactory $zeit,
	) {
	}

	/** Gehört der Schlüssel auf diesem Server zum eingetragenen Speicher? Nein, wenn der Speicher gerade gewechselt wurde. */
	public function passt(): bool {
		if (!$this->dienst->eingerichtet()) {
			return false;
		}
		$gemerkt = $this->config->getValueString(Application::APP_ID, self::ZIEL, '', true);
		// Leer: über occ eingerichtet
		return $gemerkt === '' || $gemerkt === $this->ort();
	}

	/** Schlüssel und Speicher gehören zusammen: nach dem Anlegen, Verbinden oder erkannter eigener Ablage */
	public function zielMerken(): void {
		$this->config->setValueString(Application::APP_ID, self::ZIEL, $this->ort(), true);
	}

	/** Ab jetzt eine andere Ablage: Sicherungen von vorher liegen nicht darin */
	public function neueAblage(): void {
		$this->config->setValueInt(Application::APP_ID, self::SEIT, $this->zeit->getTime(), true);
	}

	/** Seit wann in die jetzige Ablage gesichert wird; 0 = von Anfang an */
	public function speicherSeit(): int {
		return $this->config->getValueInt(Application::APP_ID, self::SEIT, 0, true);
	}

	public function fertig(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::FERTIG);
	}

	public function fertigSetzen(bool $fertig): void {
		$this->config->setValueBool(Application::APP_ID, self::FERTIG, $fertig);
	}

	/** Nach einem neuen Notfallschlüssel: eine zweite Gruppe auswählen, die der Admin eingeben muss. */
	public function frageStellen(#[\SensitiveParameter] string $notfall): void {
		$gruppen = explode('-', $notfall);
		$andere = array_values(array_diff(range(1, count($gruppen)), [$this->dienst->notfallFrage()]));
		$nr = $andere[random_int(0, max(0, count($andere) - 1))] ?? 1;
		$this->config->setValueString(Application::APP_ID, self::FRAGE, $this->crypto->encrypt((string)$nr . ':' . ($gruppen[$nr - 1] ?? '')), true, true);
	}

	/** @return list<int> Nummern der Gruppen, die noch einzugeben sind, aufsteigend; leer = bestätigt */
	public function fragen(): array {
		$erste = $this->dienst->notfallFrage();
		if ($erste === null) {
			return [];
		}
		$zweite = $this->zweite();
		$aus = $zweite === null ? [$erste] : [$erste, $zweite['nr']];
		sort($aus);
		return $aus;
	}

	/**
	 * @param array<array-key, mixed> $antworten Nummer der Gruppe => Eingabe
	 * @return bool false = mindestens eine Gruppe stimmt nicht
	 */
	public function bestaetigen(#[\SensitiveParameter] array $antworten): bool {
		$zweite = $this->zweite();
		if ($zweite !== null) {
			$g = Notfallschluessel::gruppe(self::text($antworten, $zweite['nr']));
			if ($g === null || $zweite['antwort'] === '' || !hash_equals($zweite['antwort'], $g)) {
				return false;
			}
		}
		$erste = $this->dienst->notfallFrage();
		if ($erste !== null && !$this->dienst->notfallBestaetigen(self::text($antworten, $erste))) {
			return false;
		}
		$this->frageLoeschen();
		return true;
	}

	public function frageLoeschen(): void {
		$this->config->deleteKey(Application::APP_ID, self::FRAGE);
	}

	/** Nach dem Trennen vom Speicher: alles wieder auf Anfang */
	public function vergessen(): void {
		foreach ([self::FERTIG, self::ZIEL, self::FRAGE, self::SEIT] as $k) {
			$this->config->deleteKey(Application::APP_ID, $k);
		}
	}

	private function ort(): string {
		$stand = $this->ziele->gespeichert();
		if ($stand === null) {
			return '-';
		}
		return hash('sha256', json_encode([$stand['art'], array_intersect_key($stand['werte'], array_flip(self::ORT))], JSON_THROW_ON_ERROR));
	}

	/** @return array{nr: int, antwort: string}|null */
	private function zweite(): ?array {
		$v = $this->config->getValueString(Application::APP_ID, self::FRAGE, '', true);
		if ($v === '' || $this->dienst->notfallFrage() === null) {
			return null;
		}
		try {
			$t = explode(':', $this->crypto->decrypt($v), 2);
		} catch (\Exception) {
			return null;
		}
		return ['nr' => (int)$t[0], 'antwort' => $t[1] ?? ''];
	}

	/** @param array<array-key, mixed> $antworten */
	private static function text(#[\SensitiveParameter] array $antworten, int $nr): string {
		/** @var mixed $v */
		$v = $antworten[$nr] ?? '';
		return is_string($v) ? $v : '';
	}
}
