<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Dateien;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Baumformat;
use OCA\Komplettsicherung\Ablage\BaumLeser;
use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Luecken;
use OCA\Komplettsicherung\Lauf\Punkt;
use OCA\Komplettsicherung\Lauf\Stoppuhr;
use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\Encryption\IManager as Verschluesselung;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * Holt Dateien und Ordner aus einem Stand über die Dateiverwaltung der Nextcloud zurück. So bleiben Versionen überschriebener Dateien
 * erhalten, und Kontingent, Rechte und Dateilisten stimmen. Was sich nicht zurückholen lässt, steht im Ergebnis.
 *
 * Jede Datei ist ein Schritt; nach einem Abbruch geht es bei der angefangenen Datei weiter.
 *
 * @psalm-import-type Eintrag from Baumformat
 */
class Rueckhollauf {
	public const HOLEN = 'holen';
	public const NEU = 'neu';
	public const ORT = 'ort';

	/** Hinweis: Diesen Pfad gibt es im Stand nicht */
	public const FEHLT = 'holen_nicht_im_stand';

	private const FEHLER_DATEN = 'holen_daten_beschaedigt';
	private const FEHLER_SCHREIBEN = 'holen_nicht_geschrieben';
	private const FEHLER_PLATZ = 'holen_kein_platz';
	private const FEHLER_NAME = 'holen_name_nicht_erlaubt';
	/** An der Stelle liegt etwas anderer Art (Ordner statt Datei oder umgekehrt) */
	private const FEHLER_ART = 'holen_anderes_vorhanden';
	/** Dort ist inzwischen eine Freigabe oder ein anderer Speicher eingehängt */
	private const FEHLER_FREMD = 'holen_fremder_speicher';
	private const VERWEIS = 'holen_verweis';

	private const PUNKT = 5.0;
	private const PFADE_HOECHSTENS = 1000;
	/** So viel bleibt neben einer Zwischendatei auf der Platte frei */
	private const PLATZ_RESERVE = 104857600;
	private const STUECK = 1048576;

	public function __construct(
		private Stoebern $stoebern,
		private BaumLeser $leser,
		private BlockQuelle $quelle,
		private AblageDienst $dienst,
		private IRootFolder $dateien,
		private IUserManager $nutzer,
		private Verschluesselung $verschluesselung,
		private Nextcloudpfade $pfade,
		private Luecken $luecken,
		private Dateischreiber $schreiber,
		private Vermietung $miete,
		private IFactory $sprachen,
		private Konfig $konfig,
	) {
	}

	/**
	 * Prüft den Auftrag und liefert den Zwischenstand für einen neuen Lauf.
	 *
	 * @param list<string> $pfade
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException
	 * @throws LaufFehler
	 */
	public function anfang(string $stand, array $pfade, string $wohin, ?string $nutzer): array {
		if (!$this->dienst->eingerichtet()) {
			throw new LaufFehler(LaufFehler::NICHT_EINGERICHTET);
		}
		if ($this->verschluesselung->isEnabled()) {
			throw new LaufFehler(LaufFehler::VERSCHLUESSELUNG);
		}
		if (!Namen::istStand($stand) || $pfade === [] || count($pfade) > self::PFADE_HOECHSTENS || !in_array($wohin, [self::NEU, self::ORT], true)) {
			throw new \InvalidArgumentException('auftrag');
		}
		$auftraege = [];
		foreach ($pfade as $p) {
			$p = trim($p, '/');
			[$wurzel, $teile] = Stoebern::zerlegen($p);
			$eigen = $wurzel === Nextcloudpfade::DATEN && count($teile) >= 2 && $teile[1] === 'files';
			// Ordner eines Nutzers gewählt: gemeint sind seine Dateien
			$besitzer = $teile[0] ?? '';
			if ($wurzel === Nextcloudpfade::DATEN && count($teile) === 1 && $this->nutzer->userExists($besitzer)) {
				$p .= '/files';
				$teile[] = 'files';
				$eigen = true;
			}
			$uid = $wohin === self::ORT ? ($eigen ? $besitzer : null) : ($nutzer ?? ($eigen ? $besitzer : null));
			$u = $uid === null ? null : $this->nutzer->get($uid);
			if ($u === null) {
				throw new \InvalidArgumentException($uid === null ? 'nutzer_fehlt' : 'nutzer_unbekannt');
			}
			if ($wohin === self::ORT && realpath($u->getHome()) !== $this->pfade->datenverzeichnis() . '/' . $besitzer) {
				throw new \InvalidArgumentException('nutzer_ausserhalb');
			}
			$auftraege[] = ['pfad' => base64_encode($p), 'nutzer' => $u->getUID()];
		}
		return ['stand' => $stand, 'wohin' => $wohin, 'auftraege' => $auftraege, 'nr' => 0, 'stapel' => [], 'ordner' => [], 'zaehler' => ['dateien' => 0, 'bytes' => 0, 'ordner' => 0]];
	}

	/**
	 * @param array<array-key, mixed> $daten
	 * @return array<string, mixed>|null Ergebnis oder null = Zeit um
	 * @throws AblageFehler|ZielFehler|LaufFehler
	 */
	public function ausfuehren(int $lauf, string $zustand, array $daten, Zeitbudget $budget, Punkt $punkt): ?array {
		if ($this->verschluesselung->isEnabled()) {
			throw new LaufFehler(LaufFehler::VERSCHLUESSELUNG);
		}
		$auftraege = Zeile::feld($daten, 'auftraege');
		$zuletzt = new Stoppuhr();
		while (Zeile::int($daten, 'nr') < count($auftraege)) {
			$daten = $this->schritt($lauf, $daten, Zeile::feld($auftraege, Zeile::str($daten, 'nr')));
			if ($budget->abgelaufen() || $zuletzt->vergangen() >= self::PUNKT) {
				$punkt->setzen($zustand, $daten);
				$zuletzt->neu();
			}
			if ($budget->abgelaufen() && Zeile::int($daten, 'nr') < count($auftraege)) {
				return null;
			}
		}
		$punkt->setzen($zustand, $daten);
		return [];
	}

	/**
	 * Ergebnis für die Anzeige, auch nach Abbruch oder Fehler.
	 *
	 * @param array<array-key, mixed> $daten
	 * @param array<string, mixed> $ergebnis
	 * @return array<string, mixed>
	 */
	public function ergebnis(int $lauf, array $daten, array $ergebnis): array {
		return ['stand' => Zeile::str($daten, 'stand'), 'wohin' => Zeile::str($daten, 'wohin'), 'ordner' => Zeile::feld($daten, 'ordner'),
			'zaehler' => Zeile::feld($daten, 'zaehler'), 'hinweise' => $this->luecken->hinweise($lauf)] + $ergebnis;
	}

	/**
	 * Eine Datei oder ein Ordner.
	 *
	 * @param array<array-key, mixed> $daten
	 * @param array<array-key, mixed> $auftrag
	 * @return array<array-key, mixed>
	 */
	private function schritt(int $lauf, array $daten, array $auftrag): array {
		$quelle = (string)base64_decode(Zeile::str($auftrag, 'pfad'), true);
		$uid = Zeile::str($auftrag, 'nutzer');
		$heim = $this->dateien->getUserFolder($uid);
		/** @var list<array{baum: string, pfad: string, letzter: ?string}> $stapel */
		$stapel = Zeile::feld($daten, 'stapel');
		if ($stapel === []) {
			return $this->beginnen($lauf, $daten, $quelle, $uid, $heim);
		}
		$oben = $stapel[count($stapel) - 1];
		$pfad = (string)base64_decode($oben['pfad'], true);
		$letzter = $oben['letzter'] === null ? null : (string)base64_decode($oben['letzter'], true);
		$e = null;
		try {
			// Alle Dateien dieses Ordners in einem Zug, damit das Verzeichnis nicht für jede neu gelesen wird
			$beginn = new Stoppuhr();
			foreach ($this->leser->roh($oben['baum']) as $kandidat) {
				if ($letzter !== null && strcmp($kandidat['name'], $letzter) <= 0) {
					continue;
				}
				$e = $kandidat;
				$letzter = $e['name'];
				$ziel = ($pfad === '' ? '' : $pfad . '/') . $e['name'];
				if ($e['art'] === 'ordner' || $beginn->vergangen() > self::PUNKT) {
					break;
				}
				$daten = $this->eintrag($lauf, $daten, $heim, $e, $ziel);
				$e = null;
			}
		} catch (AblageFehler) {
			$this->luecken->merken($lauf, self::FEHLER_DATEN, $uid . '/' . $pfad);
			$e = null;
		}
		if ($e === null) {
			array_pop($stapel);
			$daten['stapel'] = $stapel;
			if ($stapel === []) {
				$daten['nr'] = Zeile::int($daten, 'nr') + 1;
			}
			return $daten;
		}
		$ziel = ($pfad === '' ? '' : $pfad . '/') . $e['name'];
		$stapel[count($stapel) - 1]['letzter'] = base64_encode($e['name']);
		if ($e['art'] === 'ordner') {
			if ($e['baum'] !== null && $this->ordner($lauf, $heim, $e['name'], $ziel)) {
				$stapel[] = ['baum' => $e['baum'], 'pfad' => base64_encode($ziel), 'letzter' => null];
				$daten = self::zaehlen($daten, 'ordner', 1);
			}
		} else {
			$daten = $this->eintrag($lauf, $daten, $heim, $e, $ziel);
		}
		$daten['stapel'] = $stapel;
		return $daten;
	}

	/**
	 * Auftrag beginnen: Eintrag suchen und das Ziel anlegen.
	 *
	 * @param array<array-key, mixed> $daten
	 * @return array<array-key, mixed>
	 */
	private function beginnen(int $lauf, array $daten, string $quelle, string $uid, Folder $heim): array {
		try {
			$e = $this->stoebern->finden(Zeile::str($daten, 'stand'), $quelle);
		} catch (AblageFehler $x) {
			if ($x->getMessage() === AblageFehler::FORMAT) {
				throw $x;
			}
			if ($x->getMessage() === AblageFehler::BLOCK_FEHLT && $x->stelle() === Namen::STAENDE . '/' . Zeile::str($daten, 'stand')) {
				// Vertippt oder inzwischen entfernt
				throw new LaufFehler(LaufFehler::KEIN_STAND, $x);
			}
			// Den Pfad gibt es in diesem Stand nicht: Beschädigt ist deshalb nichts
			$this->luecken->merken($lauf, $x->stelle() === Stoebern::PFAD ? self::FEHLT : self::FEHLER_DATEN, $quelle);
			$daten['nr'] = Zeile::int($daten, 'nr') + 1;
			return $daten;
		}
		[, $teile] = Stoebern::zerlegen($quelle);
		if (Zeile::str($daten, 'wohin') === self::ORT) {
			// daten/<nutzer>/files/<pfad>
			$ziel = array_slice($teile, 2);
			array_pop($ziel);
			$eltern = '';
			foreach ($ziel as $t) {
				$eltern .= ($eltern === '' ? '' : '/') . $t;
				if (!$this->ordner($lauf, $heim, $t, $eltern)) {
					$daten['nr'] = Zeile::int($daten, 'nr') + 1;
					return $daten;
				}
			}
			$pfad = implode('/', array_slice($teile, 2));
		} else {
			$ordner = Zeile::feld($daten, 'ordner');
			$neu = Zeile::str($ordner, $uid);
			if ($neu === '') {
				$ordner[$uid] = $this->neuerOrdner($heim, $uid, Zeile::str($daten, 'stand'));
				$daten['ordner'] = $ordner;
				// Erst merken, dann füllen: nach einem Abbruch geht es im selben Ordner weiter
				return $daten;
			}
			// Alle Dateien eines Nutzers oder eine ganze Wurzel: Inhalt direkt in den neuen Ordner
			$pfad = $teile === [] || (count($teile) === 2 && ($teile[1] ?? '') === 'files') ? $neu : $neu . '/' . $e['name'];
		}
		if ($e['art'] !== 'ordner') {
			$daten = $this->eintrag($lauf, $daten, $heim, $e, $pfad);
			$daten['nr'] = Zeile::int($daten, 'nr') + 1;
			return $daten;
		}
		if ($e['baum'] === null || ($pfad !== '' && !$this->ordner($lauf, $heim, basename('/' . $pfad), $pfad))) {
			$daten['nr'] = Zeile::int($daten, 'nr') + 1;
			return $daten;
		}
		$daten['stapel'] = [['baum' => $e['baum'], 'pfad' => base64_encode($pfad), 'letzter' => null]];
		return $daten;
	}

	/** Neuer, noch nicht vorhandener Ordner „Restored 2026-12-23 02.00“ im Benutzerordner, Zeit wie im Zeitplan (default_timezone) */
	private function neuerOrdner(Folder $heim, string $uid, string $stand): string {
		$u = $this->nutzer->get($uid);
		$l = $this->sprachen->get(Application::APP_ID, $this->sprachen->getUserLanguage($u));
		$zeit = (new \DateTimeImmutable('@' . (string)(Namen::standZeit($stand) ?? 0)))->setTimezone($this->konfig->zeitzone());
		$name = $l->t('Restored') . ' ' . $zeit->format('Y-m-d H.i');
		$frei = $name;
		for ($i = 2; $heim->nodeExists($frei); $i++) {
			$frei = $name . ' (' . $i . ')';
		}
		$heim->newFolder($frei);
		return $frei;
	}

	private function ordner(int $lauf, Folder $heim, string $name, string $pfad): bool {
		if (!Pfad::nameErlaubt($name)) {
			$this->luecken->merken($lauf, self::FEHLER_NAME, $pfad);
			return false;
		}
		try {
			$da = self::knoten($heim, $pfad);
			if ($da === null) {
				$heim->newFolder($pfad);
				return true;
			}
			if (!$da instanceof Folder) {
				$this->luecken->merken($lauf, self::FEHLER_ART, $pfad);
				return false;
			}
			if (self::fremd($heim, $da)) {
				$this->luecken->merken($lauf, self::FEHLER_FREMD, $pfad);
				return false;
			}
			return true;
		} catch (LaufFehler $e) {
			throw $e;
		} catch (\Exception) {
			$this->luecken->merken($lauf, self::FEHLER_SCHREIBEN, $pfad);
			return false;
		}
	}

	/**
	 * Eine Datei zurückholen.
	 *
	 * @param array<array-key, mixed> $daten
	 * @param Eintrag $e
	 * @return array<array-key, mixed>
	 */
	private function eintrag(int $lauf, array $daten, Folder $heim, array $e, string $pfad): array {
		if ($e['art'] === 'link') {
			$this->luecken->merken($lauf, self::VERWEIS, $pfad);
			return $daten;
		}
		if (!Pfad::nameErlaubt($e['name'])) {
			$this->luecken->merken($lauf, self::FEHLER_NAME, $pfad);
			return $daten;
		}
		$neu = false;
		try {
			$da = self::knoten($heim, $pfad);
			if ($da !== null && !$da instanceof File) {
				$this->luecken->merken($lauf, self::FEHLER_ART, $pfad);
				return $daten;
			}
			if ($da !== null && self::fremd($heim, $da)) {
				$this->luecken->merken($lauf, self::FEHLER_FREMD, $pfad);
				return $daten;
			}
			if ($da !== null && $this->schreiber->gleich($da, $e['groesse'], $this->kennungen($e))) {
				if ($da->getMTime() !== $e['mtime']) {
					$da->touch($e['mtime']);
				}
				return self::zaehlen(self::zaehlen($daten, 'dateien', 1), 'bytes', $e['groesse']);
			}
			if ($da === null && $e['groesse'] <= Dateischreiber::KLEIN
				&& $this->schreiber->anlegen($heim, $pfad, implode('', iterator_to_array($this->inhalt($e), false)), $e['mtime'])) {
				return self::zaehlen(self::zaehlen($daten, 'dateien', 1), 'bytes', $e['groesse']);
			}
			if ($da !== null) {
				// Beim Überschreiben leert Nextcloud die alte Datei zuerst. Vorher muss der ganze Inhalt geprüft auf dieser Platte liegen
				$inhalt = $this->zwischendatei($e);
				if ($inhalt === null) {
					$this->luecken->merken($lauf, self::FEHLER_PLATZ, $pfad);
					return $daten;
				}
			} else {
				$inhalt = $this->inhalt($e);
			}
			$strom = BlockStrom::oeffnen($inhalt);
			try {
				if ($da !== null) {
					$da->putContent($strom);
				} else {
					// Inhalt gleich mitgeben: Erst leer anlegen und dann füllen kostet je Datei etwa die doppelte Zahl an Datenbankschritten
					$neu = true;
					$heim->newFile($pfad, $strom);
				}
			} finally {
				/** @psalm-suppress RedundantConditionGivenDocblockType Nextcloud schließt ihn je nach Speicher selbst */
				if (is_resource($strom)) {
					fclose($strom);
				}
			}
			$fertig = $heim->get($pfad);
			if ($fertig->getSize() !== $e['groesse']) {
				$this->luecken->merken($lauf, self::FEHLER_SCHREIBEN, $pfad);
				return $daten;
			}
			$fertig->touch($e['mtime']);
			return self::zaehlen(self::zaehlen($daten, 'dateien', 1), 'bytes', $e['groesse']);
		} catch (ZielFehler|LaufFehler $x) {
			// Speicher weg: Der ganze Lauf wartet und macht mit dieser Datei weiter
			self::entfernen($heim, $pfad, $neu);
			throw $x;
		} catch (AblageFehler) {
			self::entfernen($heim, $pfad, $neu);
			$this->luecken->merken($lauf, self::FEHLER_DATEN, $pfad);
		} catch (\Exception) {
			// Kontingent, gesperrte Datei, Rechte
			self::entfernen($heim, $pfad, $neu);
			$this->luecken->merken($lauf, self::FEHLER_SCHREIBEN, $pfad);
		}
		return $daten;
	}

	/**
	 * Klartext der Datei, Block für Block. Die Summe muss zur Größe passen.
	 *
	 * @param Eintrag $e
	 * @return \Generator<int, string>
	 */
	private function inhalt(array $e): \Generator {
		$summe = 0;
		foreach ($this->leser->dateiBloecke($e) as $id) {
			$block = $this->quelle->holen('d', $id);
			$summe += strlen($block);
			$this->miete->verlaengern();
			yield $block;
		}
		if ($summe !== $e['groesse']) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, 'groesse');
		}
	}

	/**
	 * Den ganzen Inhalt holen, prüfen und in eine Datei im eigenen Arbeitsordner legen. Sie hat keinen Namen mehr, sobald sie offen ist:
	 * Nach einem Abbruch bleibt nichts liegen.
	 *
	 * @param Eintrag $e
	 * @return \Generator<int, string>|null null = dafür ist kein Platz
	 * @throws AblageFehler|ZielFehler|LaufFehler
	 */
	private function zwischendatei(array $e): ?\Generator {
		$ordner = $this->pfade->arbeitsordner();
		$frei = $this->frei($ordner);
		if ($frei !== null && $frei < $e['groesse'] + self::PLATZ_RESERVE) {
			return null;
		}
		$datei = $ordner . '/holen-' . bin2hex(random_bytes(8));
		$h = @fopen($datei, 'x+b');
		if ($h === false) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
		@unlink($datei);
		foreach ($this->inhalt($e) as $block) {
			if (@fwrite($h, $block) !== strlen($block)) {
				fclose($h);
				return null;
			}
		}
		if (!@fflush($h) || !rewind($h)) {
			fclose($h);
			return null;
		}
		return $this->stuecke($h, $e['groesse']);
	}

	/**
	 * @param resource $h
	 * @return \Generator<int, string>
	 */
	private function stuecke($h, int $groesse): \Generator {
		try {
			while ($groesse > 0) {
				$t = fread($h, min(self::STUECK, $groesse));
				if ($t === false || $t === '') {
					throw new \RuntimeException('zwischendatei');
				}
				$groesse -= strlen($t);
				$this->miete->verlaengern();
				yield $t;
			}
		} finally {
			fclose($h);
		}
	}

	/** Freier Platz in Byte, null = nicht feststellbar */
	protected function frei(string $ordner): ?int {
		$f = @disk_free_space($ordner);
		return $f === false ? null : (int)$f;
	}

	/**
	 * @param Eintrag $e
	 * @return \Generator<int, string>
	 */
	private function kennungen(array $e): \Generator {
		foreach ($this->leser->dateiBloecke($e) as $id) {
			$this->miete->verlaengern();
			yield $id;
		}
	}

	private static function knoten(Folder $heim, string $pfad): ?Node {
		try {
			return $heim->get($pfad);
		} catch (NotFoundException) {
			return null;
		}
	}

	/** Liegt der Knoten in einem anderen Speicher als die eigenen Dateien des Nutzers (Freigabe, externer Speicher)? */
	private static function fremd(Folder $heim, Node $n): bool {
		return $n->getMountPoint()->getMountPoint() !== $heim->getMountPoint()->getMountPoint();
	}

	/** Eine angefangene neue Datei wegnehmen */
	private static function entfernen(Folder $heim, string $pfad, bool $neu): void {
		if (!$neu) {
			return;
		}
		try {
			// Bricht das Schreiben mittendrin ab, kennt Nextcloud die halbe Datei noch nicht: erst eintragen, dann löschen
			(self::knoten($heim, $pfad) ?? $heim->newFile($pfad))->delete();
		} catch (\Exception) {
			// bleibt liegen, steht als Fehler im Ergebnis
		}
	}

	/**
	 * @param array<array-key, mixed> $daten
	 * @return array<array-key, mixed>
	 */
	private static function zaehlen(array $daten, string $was, int $um): array {
		$z = Zeile::feld($daten, 'zaehler');
		$z[$was] = Zeile::int($z, $was) + $um;
		$daten['zaehler'] = $z;
		return $daten;
	}
}
