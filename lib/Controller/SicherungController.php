<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Controller;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Besitzwechsel;
use OCA\Komplettsicherung\Ablage\Staende;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Oberflaeche\Antworter;
use OCA\Komplettsicherung\Oberflaeche\Lage;
use OCA\Komplettsicherung\Oberflaeche\Pfadtext;
use OCA\Komplettsicherung\Oberflaeche\Suche;
use OCA\Komplettsicherung\Quelle\Nextcloudpfade;
use OCA\Komplettsicherung\Rueckholung\Dateien\Stoebern;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserManager;

/**
 * Sichern, Stände ansehen, Dateien zurückholen. Ohne NoAdminRequired und ohne delegierte Verwaltung: nur echte Admins.
 *
 * @psalm-type Fund = array{name: string, pfad: string, art: 'datei'|'ordner'|'link', groesse: int, mtime: int, zahl: int}
 * @psalm-api
 */
class SicherungController extends Controller {
	private const JE_SEITE = 200;
	private const SUCHEN = 8;
	private const ARBEITEN = 20;

	public function __construct(
		IRequest $request,
		private Laufdienst $laeufe,
		private Besitzwechsel $besitz,
		private Staende $staende,
		private Stoebern $stoebern,
		private Suche $suche,
		private Lage $lage,
		private Antworter $antworter,
		private IUserManager $nutzer,
		private IAppConfig $config,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Vormerken; gesichert wird im Hintergrund */
	#[FrontpageRoute(verb: 'POST', url: '/api/sicherung/starten')]
	public function starten(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			if ($this->besitz->noetig() !== null) {
				throw new AblageFehler(AblageFehler::ANDERER_SERVER);
			}
			$this->laeufe->sichern('hand');
			return ['lage' => $this->lage->daten()];
		});
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/sicherung/abbrechen')]
	public function abbrechen(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			$this->laeufe->abbrechen();
			return ['lage' => $this->lage->daten()];
		});
	}

	/**
	 * Ein kurzes Stück weiterarbeiten. Nur für Server ohne Cron: Dort laufen Hintergrundaufgaben ohnehin in Seitenaufrufen, und eine
	 * offene Seite ist das Einzige, was sie antreibt.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/api/sicherung/weiter')]
	public function weiter(): JSONResponse {
		return $this->antworter->antworten(function (): array {
			if ($this->config->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'ajax') {
				$this->laeufe->weiter(new Zeitbudget(self::ARBEITEN));
			}
			return ['lage' => $this->lage->daten()];
		});
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/staende')]
	public function staende(): JSONResponse {
		return $this->antworter->kurz(fn (): array => ['staende' => array_map(
			static fn (array $s): array => ['zaehler' => (object)$s['zaehler'], 'hinweise' => array_values($s['hinweise'])] + $s,
			$this->staende->liste(),
		)]);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/staende/ordner')]
	public function ordner(string $stand = '', string $pfad = '', ?string $nach = null): JSONResponse {
		return $this->antworter->kurz(function () use ($stand, $pfad, $nach): array {
			$roh = Pfadtext::her($pfad);
			$s = $this->stoebern->blaettern($stand, $roh, $nach === null ? null : Pfadtext::her($nach), self::JE_SEITE);
			return ['eintraege' => array_map($this->eintrag(...), $s['eintraege']), 'weiter' => $s['weiter'] === null ? null : Pfadtext::hin($s['weiter'])];
		});
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/staende/suche')]
	public function suche(string $stand = '', string $begriff = '', string $in = '', ?string $ab = null): JSONResponse {
		return $this->antworter->kurz(function () use ($stand, $begriff, $in, $ab): array {
			$s = $this->suche->suchen($stand, $begriff, Pfadtext::her($in), $ab === null ? null : Pfadtext::her($ab), new Zeitbudget(self::SUCHEN));
			return ['treffer' => array_map($this->eintrag(...), $s['treffer']), 'weiter' => $s['weiter'] === null ? null : Pfadtext::hin($s['weiter'])] + $s;
		});
	}

	/**
	 * Dateien und Ordner zurückholen, im Hintergrund
	 *
	 * @param array<array-key, mixed> $pfade
	 * @param string $wohin neu = in einen neuen Ordner, ort = an den alten Platz
	 * @param string|null $nutzer wer den neuen Ordner bekommt; null = der Eigentümer
	 */
	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/staende/holen')]
	public function holen(string $stand = '', array $pfade = [], string $wohin = '', ?string $nutzer = null): JSONResponse {
		return $this->antworter->antworten(function () use ($stand, $pfade, $wohin, $nutzer): array {
			if ($wohin !== 'neu' && $wohin !== 'ort') {
				throw new \InvalidArgumentException('auftrag');
			}
			$roh = [];
			/** @var mixed $p */
			foreach ($pfade as $p) {
				$roh[] = is_string($p) ? Pfadtext::her($p) : throw new \InvalidArgumentException('auftrag');
			}
			$this->laeufe->holen($stand, $roh, $wohin, $nutzer, 'hand');
			return ['lage' => $this->lage->daten()];
		});
	}

	/**
	 * @param Fund $e
	 * @return array{name: string, pfad: string, art: string, groesse: int, mtime: int, zahl: int, konto: string|null} konto: Anzeigename, wenn der
	 *                                                                                                                 Ordner einem Konto dieser Nextcloud gehört
	 */
	private function eintrag(array $e): array {
		$konto = $e['pfad'] === Nextcloudpfade::DATEN . '/' . $e['name'] ? $this->nutzer->getDisplayName($e['name']) : null;
		return ['name' => Pfadtext::anzeige($e['name']), 'pfad' => Pfadtext::hin($e['pfad']), 'konto' => $konto] + $e;
	}
}
