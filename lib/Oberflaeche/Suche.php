<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Oberflaeche;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Rueckholung\Dateien\Stoebern;
use OCA\Komplettsicherung\Ziel\ZielFehler;

/**
 * Sucht Namen in einem Stand. Jeder Ordner muss vom Speicher gelesen werden, deshalb arbeitet eine Anfrage nur kurz und nennt
 * die Stelle, an der die nächste weitermacht.
 *
 * @psalm-type Fund = array{name: string, pfad: string, art: 'datei'|'ordner'|'link', groesse: int, mtime: int, zahl: int}
 */
class Suche {
	private const JE_SEITE = 500;
	private const TREFFER = 100;

	private int $unlesbar = 0;

	public function __construct(
		private Stoebern $stoebern,
	) {
	}

	/**
	 * @param string $in Ordner, in dem gesucht wird, z. B. „daten/alice/files“
	 * @param string|null $ab Wert „weiter“ der vorigen Antwort
	 * @return array{treffer: list<Fund>, weiter: ?string, durchsucht: int, unlesbar: int} weiter = null: alles durchsucht
	 * @throws \InvalidArgumentException Pfad nicht erlaubt
	 * @throws AblageFehler|ZielFehler
	 */
	public function suchen(string $stand, string $begriff, string $in, ?string $ab, Zeitbudget $budget): array {
		$begriff = trim($begriff);
		if ($begriff === '' || $in === '') {
			throw new \InvalidArgumentException('begriff');
		}
		$rest = [];
		if ($ab !== null && $ab !== '') {
			if (!str_starts_with($ab, $in . '/')) {
				throw new \InvalidArgumentException('pfad');
			}
			$rest = explode('/', substr($ab, strlen($in) + 1));
		} else {
			// Ordner selbst prüfen, damit ein falscher Pfad auffällt und nicht als „nichts gefunden“ endet
			$this->stoebern->blaettern($stand, $in, null, 1);
		}
		$this->unlesbar = 0;
		$treffer = [];
		$zahl = 0;
		foreach ($this->gang($stand, $in, $rest) as $e) {
			$zahl++;
			if (mb_stripos(mb_scrub($e['name'], 'UTF-8'), $begriff, 0, 'UTF-8') !== false) {
				$treffer[] = $e;
			}
			if ($budget->abgelaufen() || count($treffer) >= self::TREFFER) {
				// Schrägstrich am Ende = dieser Ordner ist als Nächstes dran
				return ['treffer' => $treffer, 'weiter' => $e['pfad'] . ($e['art'] === 'ordner' ? '/' : ''), 'durchsucht' => $zahl, 'unlesbar' => $this->unlesbar];
			}
		}
		return ['treffer' => $treffer, 'weiter' => null, 'durchsucht' => $zahl, 'unlesbar' => $this->unlesbar];
	}

	/**
	 * Alle Einträge unter $pfad, jeder Ordner direkt vor seinem Inhalt.
	 *
	 * @param list<string> $rest Weg zum zuletzt gemeldeten Eintrag; ein leerer letzter Teil heißt, sein Inhalt fehlt noch
	 * @return \Generator<int, Fund>
	 */
	private function gang(string $stand, string $pfad, array $rest): \Generator {
		$nach = null;
		$erster = array_shift($rest);
		if ($erster !== null && $erster !== '') {
			if ($rest !== []) {
				yield from $this->gang($stand, $pfad . '/' . $erster, $rest);
			}
			$nach = $erster;
		}
		do {
			try {
				$seite = $this->stoebern->blaettern($stand, $pfad, $nach, self::JE_SEITE);
			} catch (AblageFehler) {
				$this->unlesbar++;
				return;
			}
			foreach ($seite['eintraege'] as $e) {
				yield $e;
				if ($e['art'] === 'ordner') {
					yield from $this->gang($stand, $e['pfad'], []);
				}
			}
			$nach = $seite['weiter'];
		} while ($nach !== null);
	}
}
