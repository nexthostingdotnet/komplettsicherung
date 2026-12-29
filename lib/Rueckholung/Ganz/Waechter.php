<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/**
 * Während der Vorbereitung läuft die alte Nextcloud im Wartungsmodus. Stirbt der Prozess (Strg+C, kill, Speicher voll, Verbindung weg), bliebe
 * sie dort: Ohne Apps gäbe es weder die Seite noch die Befehle zum Fortsetzen. Deshalb wartet ein zweiter, sonst untätiger Prozess
 * (rettung.php --waechter) auf das Ende des ersten und schaltet den Wartungsmodus dann aus, solange noch nichts getauscht ist.
 *
 * Er wartet auf eine Dateisperre, die mit dem ersten Prozess verschwindet. Reißt es beide mit, etwa beim Neustart des Servers, hilft
 * rettung.php --fortsetzen oder --zurueck.
 */
final class Waechter {
	private const DATEI = '/waechter.sperre';
	/** Zehntelsekunden: Beim Sterben gibt das System die Sperren nacheinander frei */
	private const GEDULD = 50;

	/** @var resource|null */
	private $sperre = null;
	/** @var resource|null ohne den Verweis räumte PHP den Kindprozess sofort ab */
	private $prozess = null;

	public function __construct(
		private Protokoll $protokoll,
	) {
	}

	/** Vor dem Einschalten des Wartungsmodus rufen. Geht es nicht, geht die Rückholung trotzdem weiter. */
	public function aufstellen(string $wurzel): void {
		if (PHP_SAPI !== 'cli' || !function_exists('proc_open')) {
			return;
		}
		$h = @fopen($this->protokoll->ordner() . self::DATEI, 'ce');
		if ($h === false || !flock($h, LOCK_EX)) {
			return;
		}
		$this->sperre = $h;
		$rohre = [];
		$p = @proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/rettung.php', '--waechter', '--nextcloud=' . $wurzel],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rohre, $wurzel);
		$this->prozess = is_resource($p) ? $p : null;
	}

	/** Die Vorbereitung ist zu Ende, so oder so: Der zweite Prozess sieht nach und endet */
	public function entlassen(): void {
		if ($this->sperre !== null) {
			$h = $this->sperre;
			$this->sperre = null;
			fclose($h);
		}
		if ($this->prozess !== null) {
			$p = $this->prozess;
			$this->prozess = null;
			proc_close($p);
		}
	}

	/**
	 * Im zweiten Prozess: warten, dann aufräumen
	 *
	 * @psalm-api rettung.php
	 * @return bool true = der Wartungsmodus war noch an und ist jetzt aus
	 */
	public function warten(KonfigDatei $konfig): bool {
		if (function_exists('posix_setsid')) {
			// Strg+C und das Schließen des Fensters treffen sonst beide
			@posix_setsid();
		}
		$h = @fopen($this->protokoll->ordner() . self::DATEI, 'ce');
		if ($h === false || !flock($h, LOCK_SH)) {
			return false;
		}
		for ($i = 0; $i < self::GEDULD && $this->noetig($konfig); $i++) {
			try {
				$this->protokoll->sperren();
			} catch (GanzFehler) {
				usleep(100000);
				continue;
			}
			try {
				if ($this->noetig($konfig)) {
					$konfig->wartung(false);
					return true;
				}
			} finally {
				$this->protokoll->freigeben();
			}
		}
		return false;
	}

	private function noetig(KonfigDatei $konfig): bool {
		$this->protokoll->laden();
		return $this->protokoll->text('zustand') === Umschalter::VORBEREITEN && ($konfig->lesen()['maintenance'] ?? false) === true;
	}
}
