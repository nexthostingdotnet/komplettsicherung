<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Unerreichbar;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Db\Zeile;
use OCP\IAppConfig;
use OCP\IConfig;

/** Einstellungen mit festen Wertebereichen und die dauerhaften Merker des Kerns (IAppConfig). */
class Konfig {
	/** Merker, die occ komplettsicherung:entfernen löscht; die Einstellungen der Ziele gehören nicht dazu */
	private const MERKER = ['gc_epoche', 'gc_zuletzt', 'gc_rest', 'gc_menge', 'gc_portion', 'umpacken_zuletzt', 'index_zahl', 'voll_noetig', 'voll_zuletzt', 'pruefung', 'letzte_gute', 'zeitplan_seit',
		'sperre_marke', 'sperre_fremd', 'speicher_stand', 'gemeldet', 'reste', 'gc_fremde', 'schaeden', 'sicht_alt', 'nummer_offen', 'schadensliste', 'alles_lesen',
		'vormerkungen_alt', 'gc_ab', 'unerreichbar', 'wenig_heile', 'platz_voll', 'liste_marke', 'stand_ungeprueft', 'knapp_seit', 'suchen'];

	/** Kleinster und größter Wert */
	private const AUFBEWAHREN = ['tage' => [1, 366], 'wochen' => [0, 520], 'monate' => [0, 240]];

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	// ---- Einstellungen

	public function zeitplanAn(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'zeitplan_an');
	}

	/** Uhrzeit HH:MM in default_timezone */
	public function uhrzeit(): string {
		$v = $this->appConfig->getValueString(Application::APP_ID, 'uhrzeit', '02:00');
		return preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $v) === 1 ? $v : '02:00';
	}

	/** @return array{tage: int, wochen: int, monate: int} */
	public function aufbewahren(): array {
		return [
			'tage' => max(1, min(366, $this->appConfig->getValueInt(Application::APP_ID, 'aufbewahren_tage', 7))),
			'wochen' => max(0, min(520, $this->appConfig->getValueInt(Application::APP_ID, 'aufbewahren_wochen', 4))),
			'monate' => max(0, min(240, $this->appConfig->getValueInt(Application::APP_ID, 'aufbewahren_monate', 6))),
		];
	}

	/** Die App löscht am Ziel nie, der Speicher räumt selbst auf. */
	public function nurAnhaengen(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'nur_anhaengen');
	}

	/**
	 * @psalm-api Oberfläche
	 * @return array<string, mixed>
	 */
	public function alle(): array {
		return ['zeitplan_an' => $this->zeitplanAn(), 'uhrzeit' => $this->uhrzeit(), 'zeitzone' => $this->zeitzone()->getName(),
			'aufbewahren' => $this->aufbewahren(), 'nur_anhaengen' => $this->nurAnhaengen()];
	}

	/**
	 * @psalm-api Oberfläche
	 * @param array<array-key, mixed> $werte zeitplan_an, uhrzeit, aufbewahren_tage/_wochen/_monate, nur_anhaengen
	 */
	public function setzen(array $werte, int $jetzt): void {
		/** @var mixed $an */
		$an = $werte['zeitplan_an'] ?? null;
		if (is_bool($an)) {
			if ($an && !$this->zeitplanAn()) {
				$this->merken('zeitplan_seit', $jetzt);
			}
			$this->appConfig->setValueBool(Application::APP_ID, 'zeitplan_an', $an);
		}
		$uhrzeit = Zeile::str($werte, 'uhrzeit');
		if (preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $uhrzeit) === 1) {
			$this->appConfig->setValueString(Application::APP_ID, 'uhrzeit', $uhrzeit);
		}
		foreach (self::AUFBEWAHREN as $k => [$min, $max]) {
			$v = Zeile::intOderNull($werte, 'aufbewahren_' . $k);
			if ($v !== null) {
				$this->appConfig->setValueInt(Application::APP_ID, 'aufbewahren_' . $k, max($min, min($max, $v)));
			}
		}
		/** @var mixed $nur */
		$nur = $werte['nur_anhaengen'] ?? null;
		if (is_bool($nur)) {
			$this->appConfig->setValueBool(Application::APP_ID, 'nur_anhaengen', $nur);
		}
	}

	/**
	 * Schützen diese Einstellungen weniger als die jetzigen? Dann wird seltener gesichert oder früher gelöscht, und wer eine offene
	 * Admin-Sitzung erwischt, könnte so alte Stände loswerden. Dieselbe Regel steht für den Hinweis im Formular in src/logik.ts.
	 *
	 * @psalm-api Oberfläche
	 * @param array<array-key, mixed> $werte wie bei setzen()
	 */
	public function senktSchutz(array $werte): bool {
		if ((($werte['zeitplan_an'] ?? null) === false && $this->zeitplanAn()) || (($werte['nur_anhaengen'] ?? null) === false && $this->nurAnhaengen())) {
			return true;
		}
		$jetzt = $this->aufbewahren();
		foreach (self::AUFBEWAHREN as $k => [$min, $_max]) {
			$v = Zeile::intOderNull($werte, 'aufbewahren_' . $k);
			if ($v !== null && max($min, $v) < $jetzt[$k]) {
				return true;
			}
		}
		return false;
	}

	public function zeitzone(): \DateTimeZone {
		$z = $this->config->getSystemValueString('default_timezone', 'UTC');
		try {
			return new \DateTimeZone($z === '' ? 'UTC' : $z);
		} catch (\Exception) {
			return new \DateTimeZone('UTC');
		}
	}

	/** Hintergrundjobs laufen über System-Cron (nicht AJAX/Webcron). */
	public function cronAktiv(): bool {
		return $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron';
	}

	// ---- Merker

	/** Vergessen, was dieser Prozess schon gelesen hat: Ein anderer kann es inzwischen geändert haben */
	public function auffrischen(): void {
		$this->appConfig->clearCache();
	}

	/** @param 'gc_epoche'|'gc_zuletzt'|'gc_rest'|'gc_menge'|'gc_portion'|'umpacken_zuletzt'|'index_zahl'|'voll_noetig'|'voll_zuletzt'|'letzte_gute'|'zeitplan_seit'|'sicht_alt'|'nummer_offen'|'alles_lesen'|'vormerkungen_alt'|'gc_ab'|'wenig_heile'|'platz_voll'|'liste_marke'|'stand_ungeprueft'|'knapp_seit'|'suchen' $name */
	public function merker(string $name): int {
		return $this->appConfig->getValueInt(Application::APP_ID, $name, 0, true);
	}

	/** @param 'gc_epoche'|'gc_zuletzt'|'gc_rest'|'gc_menge'|'gc_portion'|'umpacken_zuletzt'|'index_zahl'|'voll_noetig'|'voll_zuletzt'|'letzte_gute'|'zeitplan_seit'|'sicht_alt'|'nummer_offen'|'alles_lesen'|'vormerkungen_alt'|'gc_ab'|'wenig_heile'|'platz_voll'|'liste_marke'|'stand_ungeprueft'|'knapp_seit'|'suchen' $name */
	public function merken(string $name, int $wert): void {
		$this->appConfig->setValueInt(Application::APP_ID, $name, $wert, true);
	}

	/**
	 * @param 'pruefung'|'sperre_marke'|'sperre_fremd'|'speicher_stand'|'gemeldet'|'reste'|'gc_fremde'|'schaeden'|'schadensliste'|'unerreichbar' $name
	 * @return array<array-key, mixed>
	 */
	public function feld(string $name): array {
		return $this->appConfig->getValueArray(Application::APP_ID, $name, [], true);
	}

	/**
	 * @param 'pruefung'|'sperre_marke'|'sperre_fremd'|'speicher_stand'|'gemeldet'|'reste'|'gc_fremde'|'schaeden'|'schadensliste'|'unerreichbar' $name
	 * @param array<array-key, mixed> $wert
	 */
	public function feldMerken(string $name, array $wert): void {
		$this->appConfig->setValueArray(Application::APP_ID, $name, $wert, true);
	}

	/**
	 * Aufräum-Epoche: Jeder Block trägt die Epoche, in der er zuletzt als gebraucht gesehen wurde. Eine neue Epoche heißt, dass
	 * alle Stände wieder ganz durchgegangen werden.
	 */
	public function epoche(): int {
		return max(1, $this->merker('gc_epoche'));
	}

	public function neueEpoche(): int {
		// Ein anderer Prozess kann sie inzwischen erhöht haben, und zurück darf sie nie
		$this->auffrischen();
		$e = $this->epoche() + 1;
		$this->merken('gc_epoche', $e);
		return $e;
	}

	// ---- Stände, denen etwas fehlt

	/**
	 * Stände, denen am Ziel etwas fehlt, nach der letzten Prüfung
	 *
	 * @return list<string>
	 */
	public function beschaedigteStaende(): array {
		return Zeile::texte($this->feld('schaeden'), 'staende');
	}

	/** @param list<string> $staende Ergebnis eines vollständigen Durchgangs */
	public function beschaedigteStaendeMerken(array $staende): void {
		if (!$this->schadenOffen() && array_diff($staende, $this->beschaedigteStaende()) !== []) {
			// Weder Auflistung noch Lesen haben es gemeldet: Auf einen solchen Stand darf die nächste Sicherung nicht aufbauen
			$this->merken('voll_noetig', 1);
		}
		$this->feldMerken('schaeden', ['staende' => $staende, 'offen' => false]);
	}

	/**
	 * Fehlt diesem Stand etwas? null = Es fehlt etwas, aber ob es ihn trifft, ist noch nicht nachgesehen. Auch bei einem aufgegebenen Stand, der
	 * wieder da ist, muss erst nachgesehen werden: Was unter ihm lag, kann gelöscht sein.
	 */
	public function standBeschaedigt(string $id): ?bool {
		if (in_array($id, $this->beschaedigteStaende(), true)) {
			return true;
		}
		$aufgegeben = array_fill_keys($this->aufgegebeneStaende(PHP_INT_MAX), true);
		if (!$this->schadenOffen() && !isset($aufgegeben[$id])) {
			return false;
		}
		$einzeln = Zeile::feld($this->feld('schaeden'), 'einzeln');
		return isset($einzeln[$id]) ? $einzeln[$id] === true : null;
	}

	/** Nur für diesen einen Stand nachgesehen. Gilt, bis wieder etwas auffällt oder alle durchgegangen sind. */
	public function standBeschaedigtMerken(string $id, bool $beschaedigt): void {
		$s = $this->feld('schaeden');
		$this->feldMerken('schaeden', ['einzeln' => [$id => $beschaedigt] + Zeile::feld($s, 'einzeln')] + $s);
	}

	/** Am Ziel hat sich etwas gefunden oder ist ersetzt worden, aber welche Stände das trifft, ist noch nicht nachgesehen */
	public function schadenOffen(): bool {
		return Zeile::bool($this->feld('schaeden'), 'offen');
	}

	public function schadenMelden(): void {
		// Das Verzeichnis kennt von jedem Block nur einen Ort. Was dort fehlt, liegt vielleicht noch in einem anderen Pack
		$this->merken('suchen', 1);
		$this->feldMerken('schaeden', ['staende' => $this->beschaedigteStaende(), 'offen' => true]);
	}

	/**
	 * Letzte Prüfung für die Anzeige. staende.beschaedigt = so vielen Ständen fehlt etwas, staende.offen = es fehlt etwas, und erst der nächste
	 * Lauf stellt fest, wem. Steht das Fehlende in keinem Verzeichnis mehr, etwa nach dem Wechsel des Servers, finden Auflistung und Lesen
	 * nichts; dann zählen diese Stände in der Auflistung als fehlend, denn heil ist die Ablage nicht. staende.wenig_heile = es geht kein Stand weg,
	 * auch nicht nach den Regeln; staende.gesperrt = wegen dieser Stände wird bis dahin nichts gelöscht (Unerreichbar).
	 *
	 * @return array<array-key, mixed>
	 */
	public function pruefung(): array {
		$p = $this->feld('pruefung');
		$n = count($this->beschaedigteStaende());
		$liste = Zeile::feld($p, 'auflistung') + ['zeit' => 0, 'packs' => 0, 'fehlend' => 0, 'falsch' => 0, 'fremd' => 0, 'stand_fehlt' => 0];
		if ($n > 0 && Zeile::int($liste, 'fehlend') + Zeile::int($liste, 'falsch') + Zeile::int(Zeile::feld($p, 'lesen'), 'fehler') + Zeile::int(Zeile::feld($p, 'probe'), 'fehler') === 0) {
			$p['auflistung'] = ['fehlend' => $n] + $liste;
		}
		$weg = Zeile::feld($this->feld('unerreichbar'), 'stellen');
		$gesperrt = [];
		/** @var mixed $bis */
		foreach (Zeile::feld($this->feld('unerreichbar'), 'staende') as $id => $bis) {
			if (is_int($bis) && $bis > 0) {
				$gesperrt[] = ['id' => (string)$id, 'zeit' => (int)Namen::standZeit((string)$id), 'bis' => $bis, 'weg' => isset($weg[Unerreichbar::WEG . $id])];
			}
		}
		return ['staende' => ['beschaedigt' => $n, 'offen' => $this->schadenOffen(), 'wenig_heile' => $this->merker('wenig_heile') === 1, 'gesperrt' => $gesperrt]] + $p;
	}

	/**
	 * Stände, denen Verzeichnisse fehlen oder die verschwunden waren und für die die Frist um ist (Unerreichbar): Was darunter lag, kann gelöscht sein.
	 *
	 * @return list<string>
	 */
	public function aufgegebeneStaende(int $jetzt): array {
		return array_map('strval', array_keys(array_filter(Zeile::feld($this->feld('unerreichbar'), 'staende'), static fn (mixed $bis): bool => is_int($bis) && $bis <= $jetzt)));
	}

	// ---- Stände anderer Server

	/**
	 * Stände in der Ablage, die nicht aus Läufen dieser Nextcloud stammen, beim letzten Nachsehen. Fehlt davon einer, ohne dass ihn das
	 * Aufräumen gelöscht hat, ist er verschwunden.
	 *
	 * @return list<string>
	 */
	public function fremdeStaende(): array {
		return Zeile::texte($this->feld('gc_fremde'), 'staende');
	}

	/** @param list<string> $staende */
	public function fremdeStaendeMerken(array $staende): void {
		$this->feldMerken('gc_fremde', ['staende' => $staende]);
	}

	public function merkerLoeschen(): void {
		foreach (self::MERKER as $m) {
			$this->appConfig->deleteKey(Application::APP_ID, $m);
		}
	}
}
