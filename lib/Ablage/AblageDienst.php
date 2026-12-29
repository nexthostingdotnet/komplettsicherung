<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Event\AblageVergessen;
use OCA\Komplettsicherung\Event\Bote;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCA\Komplettsicherung\Krypto\Notfallschluessel;
use OCA\Komplettsicherung\Krypto\Schluesselfach;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Notification\Melder;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\ZielQuelle;
use OCP\AppFramework\Utility\ITimeFactory;

/** Ablage anlegen, erkennen, öffnen; Notfallschlüssel und Passwort verwalten. */
class AblageDienst implements AblageZugang {
	/** Mindestlänge des freiwilligen Passworts */
	public const PASSWORT_MINDESTENS = 12;

	private ?Ablage $ablage = null;

	public function __construct(
		private ZielQuelle $ziele,
		private Schluesselspeicher $speicher,
		private Serverkennung $kennung,
		private Blockregister $register,
		private Konfig $konfig,
		private Wiederholer $wiederholer,
		private ITimeFactory $zeit,
		private Bote $bote,
		private Melder $melder,
	) {
	}

	#[\Override]
	public function ablage(): Ablage {
		if ($this->ablage === null) {
			$haupt = $this->speicher->haupt();
			$kopf = $this->speicher->kopf();
			if ($haupt === null || $kopf === null) {
				throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
			}
			$this->ablage = new Ablage($kopf->ablageId(), new GeduldigesZiel($this->ziele->oeffnen(), $this->wiederholer), $haupt);
		}
		return $this->ablage;
	}

	/** Verbindung schließen; der nächste Zugriff öffnet neu. */
	public function schliessen(): void {
		$this->ablage?->ziel->schliessen();
		$this->ablage = null;
	}

	/** @psalm-api Oberfläche */
	public function eingerichtet(): bool {
		return $this->speicher->kopf() !== null;
	}

	/**
	 * Liegt am Ziel schon eine Ablage? null = nein.
	 *
	 * @psalm-api Oberfläche
	 * @return array{ablage: string, angelegt: int, passwort: bool, eigene: bool}|null
	 * @throws AblageFehler|ZielFehler
	 */
	public function erkennen(?Speicherziel $ziel = null): ?array {
		$ziel = $this->geduldig($ziel);
		$kopf = $this->kopfAmZiel($ziel);
		if ($kopf === null) {
			return null;
		}
		return ['ablage' => $kopf->ablageId(), 'angelegt' => $kopf->angelegt(), 'passwort' => $kopf->hatPasswort(),
			'eigene' => $this->speicher->kopf()?->ablageId() === $kopf->ablageId()];
	}

	/**
	 * Neue Ablage anlegen. Liefert den Notfallschlüssel, der nur dieses eine Mal zu sehen ist. Vor der ersten Sicherung muss
	 * notfallBestaetigen() gelungen sein.
	 *
	 * @psalm-api Oberfläche
	 * @throws AblageFehler BELEGT, wenn dort schon eine Ablage liegt
	 * @throws ZielFehler
	 */
	public function anlegen(?Speicherziel $ziel = null): string {
		$ziel = $this->geduldig($ziel);
		if ($ziel->groesse(Namen::KOPF) !== null) {
			throw new AblageFehler(AblageFehler::BELEGT, Namen::KOPF);
		}
		foreach ($ziel->auflisten(Namen::STAENDE) as $name => $_) {
			// Stände ohne kopf.json: jemand hat ihn gelöscht. Keine zweite Ablage darüber anlegen
			throw new AblageFehler(AblageFehler::BELEGT, $name);
		}
		$haupt = Hauptschluessel::erzeugen();
		$notfall = Notfallschluessel::erzeugen();
		$id = Namen::neueId();
		$jetzt = $this->zeit->getTime();
		$kopf = Kopf::neu($id, $jetzt, [Schluesselfach::mitNotfall($notfall, $haupt, $id)], $haupt, 0)
			->mitBesitzer($this->kennung->sicherstellen(), $this->kennung->name(), $jetzt, $haupt);
		$this->kopfSchreiben($ziel, $kopf);
		$this->uebernehmen($kopf, $haupt);
		$this->frageStellen($notfall);
		return $notfall->text();
	}

	/**
	 * Vorhandene Ablage öffnen (nach Umzug oder Verlust dieser Nextcloud) und auf diesem Server merken. Danach darf dieser Server lesen
	 * und zurückholen; sichern darf er erst, wenn er die Ablage übernommen hat (Besitzwechsel).
	 *
	 * @psalm-api Oberfläche und Rückholung
	 * @param bool $passwort true = $geheim ist das Passwort, sonst der Notfallschlüssel
	 * @throws AblageFehler SCHLUESSEL, wenn das Geheimnis nicht passt
	 * @throws ZielFehler
	 */
	public function verbinden(#[\SensitiveParameter] string $geheim, bool $passwort = false, ?Speicherziel $ziel = null): void {
		$kopf = $this->kopfAmZiel($this->geduldig($ziel)) ?? throw new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::KOPF);
		$schluessel = $passwort ? $geheim : Notfallschluessel::lesen($geheim);
		if ($schluessel === null) {
			throw new AblageFehler(AblageFehler::SCHLUESSEL);
		}
		$offen = $kopf->oeffnen($schluessel);
		$alt = $offen['kopf']->nummer() < $this->speicher->hoechsteNummer($kopf->ablageId());
		$this->uebernehmen($offen['kopf'], $offen['haupt']);
		$this->speicher->frageLoeschen();
		if ($alt) {
			// Dieser Server kannte schon eine neuere Fassung. Ablehnen hieße, im Notfall nicht an die Sicherung zu kommen: öffnen, aber melden
			$this->melder->kopfAlt();
		}
	}

	/**
	 * Vor jedem Lauf: kopf.json am Ziel muss unsere sein. Wurde sie verändert oder gelöscht, obwohl dort Stände liegen, wird sie
	 * aus der Kopie auf diesem Server erneuert. Dasselbe gilt für eine echte, aber ältere Fassung: Mit ihr gälten ersetzte Schlüssel
	 * wieder, die Admins werden deshalb benachrichtigt. Ein leeres Ziel wird nie still neu angelegt.
	 *
	 * Nur der Besitzer kommt hier vorbei. Wer es nicht (mehr) ist, ändert am Ziel nichts, auch kopf.json nicht.
	 *
	 * Eine höhere Nummer mit der eigenen Kennung heißt: Hier läuft wieder ein früherer Zustand dieses Servers (zurückgenommene
	 * Rückholung, zurückgesetzte Maschine). Was er über die Ablage weiß, ist überholt; das steht danach in „sicht_alt“, siehe Besitzwechsel.
	 *
	 * @return 'gut'|'erneuert'|'veraltet' veraltet = dort liegt eine beschädigte oder alte, die das Ziel gerade nicht überschreiben lässt;
	 *                                     Sichern geht trotzdem, der nächste Lauf versucht es wieder
	 * @throws AblageFehler BLOCK_FEHLT, wenn das Ziel leer ist; BELEGT, wenn dort eine andere Ablage liegt; ANDERER_SERVER, wenn ein anderer Server sie führt
	 */
	public function kopfPruefen(): string {
		$a = $this->ablage();
		$eigener = $this->speicher->kopf() ?? throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		$ich = $this->kennung->wert();
		try {
			$dort = $this->kopfAmZiel($a->ziel);
		} catch (AblageFehler) {
			$dort = null;
		}
		if ($dort !== null && $dort->ablageId() === $a->id && $dort->echt($a->haupt())) {
			if ($dort->text() === $eigener->text()) {
				self::besitzPruefen($eigener, $ich);
				return 'gut';
			}
			if ($dort->nummer() > $eigener->nummer() || ($dort->nummer() === $eigener->nummer() && ($dort->besitzer() !== $ich || $eigener->besitzer() !== $ich))) {
				// Schlüssel oder Besitzer wurden an anderer Stelle gewechselt. Haben zwei Server gleichzeitig übernommen, gilt, was am Ziel
				// liegt: Das sehen beide gleich
				$this->neuerenMerken($dort, $eigener, $ich);
				self::besitzPruefen($dort, $ich);
				return 'gut';
			}
			self::besitzPruefen($eigener, $ich);
			if ($dort->nummer() === $eigener->nummer()) {
				// Zwei Stellen haben gleichzeitig die Schlüssel gewechselt. Die nächste Nummer entscheidet, sonst überschrieben sie sich abwechselnd
				$eigener = $eigener->weiter($a->haupt());
				$this->speicher->kopfMerken($eigener);
			}
			$this->melder->kopfAlt();
			return $this->kopfErneuern($a, $eigener);
		}
		if ($dort !== null && $dort->ablageId() !== $a->id) {
			throw new AblageFehler(AblageFehler::BELEGT, Namen::KOPF);
		}
		self::besitzPruefen($eigener, $ich);
		foreach ($a->ziel->auflisten(Namen::STAENDE) as $_) {
			return $this->kopfErneuern($a, $eigener);
		}
		throw new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::KOPF);
	}

	private function neuerenMerken(Kopf $dort, Kopf $eigener, ?string $ich): void {
		if ($dort->nummer() > $eigener->nummer() && $dort->besitzer() === $ich) {
			// Zuerst vormerken: Ist die Nummer erst übernommen, fällt es nicht mehr auf
			$this->konfig->merken('sicht_alt', 1);
		}
		$this->speicher->kopfMerken($dort);
	}

	/** @throws AblageFehler ANDERER_SERVER */
	private static function besitzPruefen(Kopf $kopf, ?string $ich): void {
		if ($ich === null || $kopf->besitzer() !== $ich) {
			throw new AblageFehler(AblageFehler::ANDERER_SERVER, Namen::KOPF);
		}
	}

	/**
	 * Wer führt die Ablage? Nach dem, was dieser Server zuletzt gesehen hat, ohne das Ziel zu fragen.
	 *
	 * @return array{hier: bool, wert: string, name: string, seit: int}|null null = nicht eingerichtet; name kann leer sein
	 */
	public function besitzer(): ?array {
		$kopf = $this->speicher->kopf();
		$haupt = $kopf === null ? null : $this->speicher->haupt();
		if ($kopf === null || $haupt === null) {
			return null;
		}
		return ['hier' => $kopf->besitzer() !== '' && $kopf->besitzer() === $this->kennung->wert(), 'wert' => $kopf->besitzer()] + $kopf->besitzerAngaben($haupt);
	}

	/** Kopf::besitzstand() zu dem, was besitzer() nennt; leer = nicht eingerichtet */
	public function besitzstand(): string {
		return $this->speicher->kopf()?->besitzstand() ?? '';
	}

	/**
	 * Führt die Ablage noch der, den der Admin gesehen hat? Wenn nicht, merkt sich dieser Server, wer es jetzt ist, damit die Anzeige
	 * stimmt. Am Ziel ändert sich nichts. Nur sicher, solange die Sperre gehalten wird.
	 *
	 * @param string $gesehen besitzstand(), als dem Admin der Besitzer gezeigt wurde
	 * @return Kopf die Fassung, die gilt
	 * @throws AblageFehler BESITZER_GEAENDERT; BLOCK_FEHLT, wenn das Ziel leer ist; BELEGT, wenn dort eine andere Ablage liegt
	 * @throws ZielFehler
	 */
	public function besitzVergleichen(string $gesehen): Kopf {
		$a = $this->ablage();
		$eigener = $this->speicher->kopf() ?? throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		$dort = null;
		for ($i = 0; $i < 2; $i++) {
			try {
				$dort = $this->kopfAmZiel($a->ziel);
				break;
			} catch (AblageFehler) {
				// Beschädigt, oder ein anderer schreibt sie gerade: Dann passt schon beim zweiten Lesen alles zusammen
			}
		}
		if ($dort === null) {
			$leer = true;
			foreach ($a->ziel->auflisten(Namen::STAENDE) as $_) {
				$leer = false;
				break;
			}
			if ($leer) {
				throw new AblageFehler(AblageFehler::BLOCK_FEHLT, Namen::KOPF);
			}
		}
		if ($dort !== null && $dort->ablageId() !== $a->id) {
			throw new AblageFehler(AblageFehler::BELEGT, Namen::KOPF);
		}
		// Was am Ziel liegt, gilt, außer es ist verändert oder älter als das, was dieser Server schon kennt
		$grund = $dort !== null && $dort->echt($a->haupt()) && $dort->nummer() >= $eigener->nummer() ? $dort : $eigener;
		if ($grund->besitzstand() !== $gesehen) {
			if ($grund !== $eigener) {
				$this->neuerenMerken($grund, $eigener, $this->kennung->wert());
			}
			throw new AblageFehler(AblageFehler::BESITZER_GEAENDERT, Namen::KOPF);
		}
		return $grund;
	}

	/**
	 * Diesen Server in kopf.json als Besitzer eintragen. Nur über Besitzwechsel aufrufen.
	 *
	 * @param string $gesehen siehe besitzVergleichen()
	 * @throws AblageFehler wie besitzVergleichen(); ANDERER_SERVER, wenn im selben Augenblick ein anderer übernommen hat
	 */
	public function besitzNehmen(string $gesehen): void {
		$a = $this->ablage();
		$ich = $this->kennung->sicherstellen();
		$grund = $this->besitzVergleichen($gesehen);
		$neu = $grund->mitBesitzer($ich, $this->kennung->name(), $this->zeit->getTime(), $a->haupt(), $this->speicher->hoechsteNummer($a->id));
		try {
			$this->kopfSchreiben($a->ziel, $neu);
		} catch (AblageFehler $e) {
			try {
				$dort = $this->kopfAmZiel($a->ziel);
			} catch (AblageFehler) {
				$dort = null;
			}
			if ($dort !== null && $dort->echt($a->haupt()) && $dort->besitzer() !== $ich) {
				// Genau dazwischen hat ein anderer übernommen
				throw new AblageFehler(AblageFehler::ANDERER_SERVER, Namen::KOPF);
			}
			throw $e;
		}
		$this->speicher->kopfMerken($neu);
	}

	/**
	 * Führt dieser Server die Ablage, auch nach dem, was am Ziel steht? Ändert nichts. Eine beschädigte oder ältere kopf.json ist kein Beleg.
	 *
	 * @throws ZielFehler
	 */
	public function besitzBelegt(): bool {
		$a = $this->ablage();
		$eigener = $this->speicher->kopf();
		$ich = $this->kennung->wert();
		try {
			$dort = $this->kopfAmZiel($a->ziel);
		} catch (AblageFehler) {
			return false;
		}
		return $ich !== null && $eigener !== null && $dort !== null && $dort->ablageId() === $a->id && $dort->echt($a->haupt())
			&& $dort->nummer() >= $eigener->nummer() && $dort->besitzer() === $ich;
	}

	/**
	 * kopf.json mit gleichem Inhalt und nächster Nummer schreiben. Daran erkennt ein früherer Zustand dieses Servers, der dieselbe Kennung
	 * hat, dass inzwischen ein anderer Zustand an der Ablage gearbeitet hat. Nur nach kopfPruefen() aufrufen.
	 *
	 * @return bool false = das Ziel lässt gerade kein Überschreiben zu
	 */
	public function nummerErhoehen(): bool {
		$a = $this->ablage();
		$neu = ($this->speicher->kopf() ?? throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET))->weiter($a->haupt());
		if ($this->kopfErneuern($a, $neu) === 'veraltet') {
			return false;
		}
		$this->speicher->kopfMerken($neu);
		return true;
	}

	/** @return 'erneuert'|'veraltet' */
	private function kopfErneuern(Ablage $a, Kopf $eigener): string {
		try {
			$this->kopfSchreiben($a->ziel, $eigener);
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL || $a->ziel->groesse(Namen::KOPF) === null) {
				throw $e;
			}
			return 'veraltet';
		}
		return 'erneuert';
	}

	// ---- Notfallschlüssel und Passwort

	/**
	 * Nummer der Gruppe (ab 1), die der Admin eingeben muss; null = schon bestätigt.
	 *
	 * @psalm-api Oberfläche
	 */
	public function notfallFrage(): ?int {
		return $this->speicher->frage()['gruppe'] ?? null;
	}

	/** @psalm-api Oberfläche */
	public function notfallBestaetigen(#[\SensitiveParameter] string $gruppe): bool {
		$f = $this->speicher->frage();
		if ($f === null) {
			return true;
		}
		$g = Notfallschluessel::gruppe($gruppe);
		if ($g === null || $f['antwort'] === '' || !hash_equals($f['antwort'], $g)) {
			return false;
		}
		$this->speicher->frageLoeschen();
		return true;
	}

	public function bestaetigt(): bool {
		return $this->speicher->frage() === null;
	}

	/**
	 * Neuer Notfallschlüssel; der alte öffnet die Ablage danach nicht mehr. Muss wieder bestätigt werden.
	 *
	 * @psalm-api Oberfläche
	 */
	public function notfallNeu(): string {
		$a = $this->ablage();
		$notfall = Notfallschluessel::erzeugen();
		$this->fachTauschen(Schluesselfach::NOTFALL, Schluesselfach::mitNotfall($notfall, $a->haupt(), $a->id));
		$this->frageStellen($notfall);
		return $notfall->text();
	}

	/**
	 * @psalm-api Oberfläche
	 * @param string|null $passwort null = Passwort entfernen
	 */
	public function passwortSetzen(#[\SensitiveParameter] ?string $passwort): void {
		$a = $this->ablage();
		if ($passwort !== null && mb_strlen($passwort) < self::PASSWORT_MINDESTENS) {
			throw new \InvalidArgumentException('passwort_zu_kurz');
		}
		$this->fachTauschen(Schluesselfach::PASSWORT, $passwort === null ? null : Schluesselfach::mitPasswort($passwort, $a->haupt(), $a->id));
	}

	/** Schlüssel und Verzeichnis auf diesem Server vergessen. Am Ziel ändert sich nichts. */
	public function vergessen(): void {
		$this->ablage = null;
		$this->speicher->leeren();
		$this->register->leeren();
		$this->konfig->merkerLoeschen();
		$this->bote->schicken(new AblageVergessen());
	}

	/** @param Schluesselfach::NOTFALL|Schluesselfach::PASSWORT $art */
	private function fachTauschen(string $art, ?Schluesselfach $fach): void {
		$a = $this->ablage();
		$this->kopfPruefen();
		$alt = $this->speicher->kopf() ?? throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		$neu = $alt->mitFach($art, $fach, $a->haupt());
		$this->kopfSchreiben($a->ziel, $neu);
		$this->speicher->kopfMerken($neu);
	}

	private function frageStellen(Notfallschluessel $notfall): void {
		$gruppen = $notfall->gruppen();
		$nr = random_int(1, count($gruppen));
		$this->speicher->frageMerken($nr, $gruppen[$nr - 1] ?? '');
	}

	private function uebernehmen(Kopf $kopf, Hauptschluessel $haupt): void {
		if ($this->speicher->kopf()?->ablageId() !== $kopf->ablageId()) {
			$this->register->leeren();
			$this->konfig->merkerLoeschen();
		}
		$this->speicher->merken($kopf, $haupt);
		$this->ablage = null;
	}

	private function kopfSchreiben(Speicherziel $ziel, Kopf $kopf): void {
		$text = $kopf->text();
		$ziel->schreiben(Namen::KOPF, $text);
		if (Ablage::begrenztLesen($ziel, Namen::KOPF, Kopf::HOECHSTENS) !== $text) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::KOPF);
		}
	}

	private function kopfAmZiel(Speicherziel $ziel): ?Kopf {
		if ($ziel->groesse(Namen::KOPF) === null) {
			return null;
		}
		return Kopf::lesen(Ablage::begrenztLesen($ziel, Namen::KOPF, Kopf::HOECHSTENS));
	}

	private function geduldig(?Speicherziel $ziel): Speicherziel {
		return new GeduldigesZiel($ziel ?? $this->ziele->oeffnen(), $this->wiederholer);
	}
}
