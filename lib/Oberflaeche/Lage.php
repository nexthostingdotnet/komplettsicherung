<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageDienst;
use OCA\Komplettsicherung\Ablage\Schluesselspeicher;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Nexthosting\Uebernahme;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Quelle\Voraussetzungen;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Ziel\ZielFabrik;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Encryption\IManager as Verschluesselung;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Alles, was die Oberfläche beim Öffnen und beim Nachsehen braucht. Fragt nie den Speicher, damit die Seite auch bei einem langsamen
 * oder toten Ziel sofort da ist.
 *
 * @psalm-import-type Lauf from Laufablage
 */
class Lage {
	/** genug für 14 Tage, auch wenn zwischendurch von Hand gesichert und zurückgeholt wird */
	private const LAEUFE = 60;

	public function __construct(
		private AblageDienst $dienst,
		private Schluesselspeicher $schluessel,
		private Laufdienst $laeufe,
		private Konfig $konfig,
		private ZielFabrik $ziele,
		private Einrichtung $einrichtung,
		private Voraussetzungen $voraussetzungen,
		private Verschluesselung $verschluesselung,
		private Auftraege $ganz,
		private GanzRueckholung $rueckholung,
		private Uebernahme $nexthosting,
		private IAppManager $apps,
		private IAppConfig $config,
		private IDBConnection $db,
		private ITimeFactory $zeit,
		private IL10N $l,
	) {
	}

	/** @return array<string, mixed> */
	public function daten(): array {
		$u = $this->laeufe->uebersicht(self::LAEUFE);
		$fuehrung = $this->fuehrung();
		return [
			'jetzt' => $this->zeit->getTime(),
			'ziel' => $this->ziel(),
			'eingerichtet' => $this->dienst->eingerichtet(),
			'passt' => $this->einrichtung->passt(),
			'fragen' => $this->einrichtung->fragen(),
			'fertig' => $this->einrichtung->fertig(),
			'passwort' => $this->schluessel->kopf()?->hatPasswort() ?? false,
			'hindernis' => $this->hindernis(),
			'konfig' => $this->konfig->alle(),
			'cron' => [
				'modus' => $this->config->getValueString('core', 'backgroundjobs_mode', 'ajax'),
				'zuletzt' => $this->config->getValueInt('core', 'lastcron'),
			],
			'laeufe' => array_map($this->lauf(...), $u['laeufe']),
			'offen' => $u['offen'] === null ? null : $this->lauf($u['offen']),
			'arbeitet' => $u['arbeitet'],
			'fortschritt' => $u['offen'] === null ? null : $this->fortschritt(),
			'naechster' => $u['naechster'],
			'letzte_gute' => $u['letzte_gute'],
			'speicher_seit' => $this->einrichtung->speicherSeit(),
			'pruefung' => (object)$u['pruefung'],
			'speicher' => (object)$u['speicher'],
			'verschluesselung' => $this->verschluesselung->isEnabled(),
			'ganz' => $this->ganz($fuehrung === null, $this->konfig->merker('letzte_gute')),
			'fuehrung' => $fuehrung,
			'schluessel_abgeflossen' => Fehlertext::schluesselAbgeflossen($this->l),
			'befehl' => $this->befehl(),
		];
	}

	/**
	 * So groß sind die Dateien aller Nutzer samt Papierkorb und Versionen laut Nextcloud. Vorschlag für die Größe des Speichers.
	 */
	public function groesse(): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->sum('f.size'))->from('filecache', 'f')
			->innerJoin('f', 'storages', 's', $q->expr()->eq('f.storage', 's.numeric_id'))
			->where($q->expr()->eq('f.path_hash', $q->createNamedParameter(md5(''))))
			->andWhere($q->expr()->like('s.id', $q->createNamedParameter('home::%')));
		$r = $q->executeQuery();
		/** @var mixed $summe */
		$summe = $r->fetchOne();
		$r->closeCursor();
		return is_numeric($summe) ? max(0, (int)$summe) : 0;
	}

	/** @return array<string, mixed>|null */
	private function ziel(): ?array {
		$z = $this->ziele->gespeichert();
		if ($z === null) {
			return null;
		}
		$titel = $z['art'];
		foreach ($this->ziele->arten() as $a) {
			if ($a['art'] === $z['art']) {
				$titel = $a['titel'];
			}
		}
		return ['titel' => $titel, 'werte' => (object)$z['werte'], 'gesetzt' => (object)$z['gesetzt']] + $z;
	}

	/** @return array{code: string, text: string}|null */
	private function hindernis(): ?array {
		try {
			$this->voraussetzungen->pruefen();
			return null;
		} catch (LaufFehler $e) {
			return ['code' => $e->getMessage(), 'text' => Fehlertext::text($this->l, $e->getMessage())];
		}
	}

	/**
	 * @param Lauf $lauf
	 * @return array<string, mixed>
	 */
	private function lauf(array $lauf): array {
		$e = $lauf['ergebnis'];
		// Bei Sicherungen nur Codes, bei Rückholungen ganze Hinweise
		$codes = $lauf['aufgabe'] === Laufablage::SICHERN ? Zeile::texte($e, 'hinweise') : [];
		return [
			'fehler_text' => $lauf['fehler'] === null ? null : Fehlertext::text($this->l, $lauf['fehler']),
			'hinweis_texte' => array_map(fn (string $c): string => Fehlertext::text($this->l, $c), $codes),
			'ergebnis' => (object)$e,
		] + $lauf;
	}

	/** @return array<array-key, mixed> */
	private function fortschritt(): array {
		$f = $this->laeufe->fortschritt();
		return $f === [] ? [] : ['zaehler' => (object)Zeile::feld($f, 'zaehler')] + $f;
	}

	/** @return array<string, mixed> danach = wie es nach einer Rückholung mit den Sicherungen weitergeht; leer = nichts mehr zu sagen */
	private function ganz(bool $fuehrt, int $letzteGute): array {
		try {
			$lage = $this->ganz->lage();
		} catch (GanzFehler|DatenbankFehler $e) {
			return ['wartet' => false, 'auftrag' => '', 'arbeitet' => false, 'zustand' => '', 'schritt_text' => null, 'stand' => '', 'luecken' => 0, 'rest' => '', 'liste' => '', 'sitzungen' => 0, 'abgemeldet' => false, 'offen' => false, 'danach' => '', 'hinweise' => [],
				'fehler' => $e->getMessage(), 'fehler_text' => GanzText::fehler($this->l, $e->getMessage(), $e->stelle())];
		}
		// Führt inzwischen ein anderer Server oder ist schon wieder gesichert worden, gilt der Satz nicht mehr
		$danach = $lage['zustand'] === Umschalter::FERTIG && $lage['besitz'] === $fuehrt && (!$fuehrt || $letzteGute < $lage['begonnen']);
		return [
			'offen' => Umschalter::offen($lage['zustand']),
			'danach' => $danach ? GanzText::danach($this->l, $fuehrt) : '',
			'schritt_text' => GanzText::schritt($this->l, $lage['schritt']),
			'fehler_text' => $lage['fehler'] === '' ? null : GanzText::fehler($this->l, $lage['fehler']),
			'hinweise' => array_map(fn (array $h): string => GanzText::hinweis($this->l, $h), $lage['hinweise']),
			'fortschritt' => (object)$lage['fortschritt'],
			'liste' => $lage['luecken'] === 0 ? '' : $this->rueckholung->protokoll()->ordner() . '/luecken.txt',
		] + $lage;
	}

	/**
	 * Wer die Ablage führt, wenn es nicht dieser Server ist. getrennt = er muss sich erst neu mit Nexthosting verbinden; ansehen = was es für den
	 * anderen heißt, hier nur zu lesen; folgen = was eine Übernahme heißt; besitzstand = wen das hier meint, gehört unverändert zur
	 * Übernahme dazu.
	 *
	 * @return array{getrennt: bool, text: string, ansehen: string, folgen: string, besitzstand: string}|null null = dieser
	 */
	private function fuehrung(): ?array {
		$l = $this->l;
		$a = $this->laeufe->anderer();
		$getrennt = $this->nexthosting->ersetzt();
		if ($a === null && !$getrennt) {
			return null;
		}
		$name = $a['name'] ?? '';
		// Mit dem Verbinden bei Nexthosting hat der andere seinen Zugang schon verloren, auch wenn hier noch niemand übernommen hat
		$allein = $this->nexthosting->verbunden();
		return [
			'getrennt' => $getrennt,
			'text' => $getrennt ? Fehlertext::andererServer($l, $name) . ' ' . $l->t('The connection to Nexthosting has ended.')
				: ($allein ? Fehlertext::bisherAnderer($l, $name) : Fehlertext::andererServer($l, $name)) . ' ' . Fehlertext::nurLesen($l),
			'ansehen' => $allein ? $l->t('By connecting to Nexthosting, this server has taken over the access to the storage. The other server can no longer make backups there.')
				: $l->t('Looking at it and restoring from it changes nothing for the other server.'),
			'folgen' => Fehlertext::uebernahmeFolgen($l, $name),
			'besitzstand' => $this->dienst->besitzstand(),
		];
	}

	/** @return array{nutzer: string, wurzel: string, rettung: string} für die Befehle, die der Admin selbst eintippen kann */
	private function befehl(): array {
		$n = function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
		return ['nutzer' => $n === false ? 'www-data' : $n['name'], 'wurzel' => $this->rueckholung->wurzel(), 'rettung' => $this->apps->getAppPath(Application::APP_ID) . '/rettung.php'];
	}
}
