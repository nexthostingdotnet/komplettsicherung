<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Probiert ein Speicherziel wirklich aus, bevor es verwendet wird. Die Probedatei liegt unter „probe/“ und wird am Ende gelöscht,
 * auch wenn ein Schritt scheitert.
 *
 * @psalm-type Schritt = array{schritt: string, titel: string, ergebnis: 'gut'|'fehler'|'ausgelassen', code: string, text: string, server: string}
 * @psalm-api
 */
class Zielpruefung {
	private const ORDNER = 'probe';
	/** 2 MiB: Viele Webserver nehmen ab Werk nur 1 MiB an, das fällt so beim Einrichten auf */
	private const GROESSE = 2097152;
	/** etwas mehr als ein voller Pack */
	private const PACK = 17825792;

	public function __construct(
		private IL10N $l,
		private Fehlertexte $texte,
	) {
	}

	/**
	 * @param bool $packgroesse mit einer Datei in der Größe eines echten Packs (17 MiB) prüfen; dauert auf langsamen Leitungen Minuten
	 * @return array{gut: bool, schritte: list<Schritt>}
	 */
	public function pruefen(Speicherziel $ziel, bool $packgroesse = false): array {
		$name = self::ORDNER . '/' . bin2hex(random_bytes(32));
		$inhalt = random_bytes($packgroesse ? self::PACK : self::GROESSE);
		$ersatz = random_bytes(1000);
		$laenge = strlen($inhalt);
		$plan = [
			'schreiben' => [$this->l->t('Write a file'), static function () use ($ziel, $name, $inhalt): bool {
				$ziel->schreiben($name, $inhalt);
				return $ziel->groesse($name) === strlen($inhalt);
			}],
			'auflisten' => [$this->l->t('List files'), static function () use ($ziel, $name, $laenge): bool {
				foreach ($ziel->auflisten(self::ORDNER) as $gefunden => $groesse) {
					if ($gefunden === $name) {
						return $groesse === $laenge;
					}
				}
				return false;
			}],
			'lesen' => [$this->l->t('Read the file and compare it'), static fn (): bool => hash_equals($inhalt, $ziel->lesen($name))],
			'teil' => [$this->l->t('Read part of the file'), static function () use ($ziel, $name, $inhalt, $laenge): bool {
				$ab = intdiv($laenge, 2) + 7;
				return hash_equals(substr($inhalt, $ab, 70001), $ziel->lesenTeil($name, $ab, 70001));
			}],
			'ersetzen' => [$this->l->t('Replace the file'), static function () use ($ziel, $name, $ersatz): bool {
				$ziel->schreiben($name, $ersatz);
				return hash_equals($ersatz, $ziel->lesen($name));
			}],
			'loeschen' => [$this->l->t('Delete the file'), static function () use ($ziel, $name): bool {
				$ziel->loeschen($name);
				return $ziel->groesse($name) === null;
			}],
		];
		$gut = true;
		$schritte = [];
		foreach ($plan as $schritt => [$titel, $tun]) {
			$schritte[] = $gut ? $this->schritt($schritt, $titel, $tun) : $this->ergebnis($schritt, $titel, 'ausgelassen');
			$gut = $gut && end($schritte)['ergebnis'] === 'gut';
		}
		// Aufräumen immer versuchen, auch Reste früherer, abgebrochener Prüfungen
		$aufraeumen = $this->schritt('aufraeumen', $this->l->t('Clean up'), static function () use ($ziel): bool {
			foreach ($ziel->auflisten(self::ORDNER) as $gefunden => $_groesse) {
				if (preg_match('~\Aprobe/[0-9a-f]{64}\z~', $gefunden) === 1) {
					$ziel->loeschen($gefunden);
				}
			}
			return true;
		});
		// War schon das Schreiben unmöglich, gibt es nichts aufzuräumen; ein zweiter gleicher Fehler hilft niemandem
		$schritte[] = !$gut && $aufraeumen['ergebnis'] === 'fehler' ? $this->ergebnis('aufraeumen', $aufraeumen['titel'], 'ausgelassen') : $aufraeumen;
		$ziel->schliessen();
		return ['gut' => $gut && $aufraeumen['ergebnis'] === 'gut', 'schritte' => $schritte];
	}

	/**
	 * @param \Closure(): bool $tun false: Der Speicher hat nicht das geliefert, was er sollte
	 * @return Schritt
	 */
	private function schritt(string $schritt, string $titel, \Closure $tun): array {
		try {
			return $tun()
				? $this->ergebnis($schritt, $titel, 'gut')
				: $this->ergebnis($schritt, $titel, 'fehler', ZielFehler::SERVER, $this->l->t('The storage returned something other than what was stored.'));
		} catch (ZielFehler $e) {
			return $this->ergebnis($schritt, $titel, 'fehler', $e->getMessage(), $this->texte->text($e), $e->serverText());
		}
	}

	/**
	 * @param 'gut'|'fehler'|'ausgelassen' $ergebnis
	 * @return Schritt
	 */
	private function ergebnis(string $schritt, string $titel, string $ergebnis, string $code = '', string $text = '', string $server = ''): array {
		return ['schritt' => $schritt, 'titel' => $titel, 'ergebnis' => $ergebnis, 'code' => $code, 'text' => $text, 'server' => $server];
	}
}
