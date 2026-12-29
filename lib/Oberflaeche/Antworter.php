<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Wiederholer;
use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Notification\Fehlertext;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCA\Komplettsicherung\Ziel\EingabeFehler;
use OCA\Komplettsicherung\Ziel\Fehlertexte;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Macht aus jeder Ausnahme eine Antwort mit „fehler“ (Code) und „text“ (Satz für den Admin). Nichts wird weitergeworfen: Nextcloud
 * schriebe die Aufrufwerte der Ausnahme mit ins Protokoll, und dazu gehören hier Zugangsdaten und Schlüssel.
 */
class Antworter {
	/** So viele Sekunden lang wird ein lesender Aufruf am Speicher wiederholt */
	private const GEDULD = 10;

	public function __construct(
		private Fehlertexte $zieltexte,
		private Wiederholer $wiederholer,
		private IL10N $l,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Für Aufrufe, die nur im Speicher lesen: Antwortet er nicht, kommt der Fehler nach Sekunden statt nach einer halben Minute voller
	 * Wiederholungen. Der Admin kann es selbst noch einmal versuchen, und ein hängender Speicher hält nicht alle PHP-Prozesse auf.
	 *
	 * @param \Closure(): array<string, mixed> $tun
	 */
	public function kurz(\Closure $tun, int $sekunden = self::GEDULD): JSONResponse {
		$this->wiederholer->begrenzen((new Zeitbudget($sekunden))->rest(...));
		try {
			return $this->antworten($tun);
		} finally {
			$this->wiederholer->begrenzen(null);
		}
	}

	/** @param \Closure(): array<string, mixed> $tun */
	public function antworten(\Closure $tun): JSONResponse {
		try {
			return new JSONResponse($tun());
		} catch (EingabeFehler $e) {
			return new JSONResponse(['fehler' => 'eingabe', 'text' => $this->l->t('Check the marked fields.'), 'felder' => (object)$e->felder()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (ZielFehler $e) {
			return self::konflikt($e->getMessage(), $this->zieltexte->text($e), $e->serverText());
		} catch (AblageFehler $e) {
			// Fremde Sperre am Ziel: Der andere Server arbeitet gerade oder ist mittendrin stehen geblieben
			return self::konflikt($e->getMessage(), $e->getMessage() === AblageFehler::BELEGT && $e->stelle() === Namen::SPERRE
				? $this->l->t('Another server is working in this storage folder at the moment. Try again in 30 minutes at the latest.')
				: Fehlertext::text($this->l, $e->getMessage()));
		} catch (LaufFehler $e) {
			return self::konflikt($e->getMessage(), Fehlertext::text($this->l, $e->getMessage()));
		} catch (GanzFehler|DatenbankFehler $e) {
			return self::konflikt($e->getMessage(), GanzText::fehler($this->l, $e->getMessage(), $e->stelle()));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['fehler' => $e->getMessage(), 'text' => $this->eingabe($e->getMessage())], Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			// Die Meldung selbst kann Pfade und Zugangsdaten enthalten und kommt nicht ins Protokoll
			$this->logger->error('Unerwarteter Fehler: {art} in {datei}:{zeile}', ['app' => Application::APP_ID, 'art' => $e::class, 'datei' => basename($e->getFile()), 'zeile' => $e->getLine()]);
			return self::konflikt(LaufFehler::INTERN, Fehlertext::text($this->l, LaufFehler::INTERN));
		}
	}

	private static function konflikt(string $code, string $text, string $server = ''): JSONResponse {
		return new JSONResponse(['fehler' => $code, 'text' => $text, 'server' => $server], Http::STATUS_CONFLICT);
	}

	private function eingabe(string $code): string {
		return match ($code) {
			'schutz_sinkt' => $this->l->t('These settings would protect your backups less than the current ones. Reload the page and save again with your password.'),
			'passwort_zu_kurz' => $this->l->t('The password is too short.'),
			'nutzer_fehlt', 'nutzer_unbekannt' => $this->l->t('The account does not exist on this Nextcloud. Choose where to put the files instead.'),
			'nutzer_ausserhalb' => $this->l->t('The files of this account are not in the data directory. Restore into a new folder instead.'),
			default => $this->l->t('The request was incomplete. Reload the page and try again.'),
		};
	}
}
