<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\BackgroundJob;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\Feld;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Nachlauf;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/** Rückholung der ganzen Nextcloud im nächsten Cron-Lauf, einmalig; ebenso Fortsetzen, Zurücknehmen und Aufräumen */
class WiederherstellenJob extends QueuedJob {
	public const STARTEN = 'starten';
	public const FORTSETZEN = 'fortsetzen';
	public const ZURUECK = 'zurueck';
	public const AUFRAEUMEN = 'aufraeumen';

	/** @psalm-api */
	public function __construct(
		ITimeFactory $zeit,
		private GanzRueckholung $rueckholung,
		private Nachlauf $nachlauf,
		private LoggerInterface $logger,
	) {
		parent::__construct($zeit);
	}

	/** Was soll dieser Auftrag tun? Unbekanntes gilt als Rückholung und scheitert dort am fehlenden Stand. */
	public static function was(mixed $argument): string {
		$was = is_array($argument) ? Feld::textOderNull($argument, 'was') : null;
		return in_array($was, [self::FORTSETZEN, self::ZURUECK, self::AUFRAEUMEN], true) ? $was : self::STARTEN;
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		$stand = is_array($argument) ? Feld::textOderNull($argument, 'stand') ?? '' : '';
		if (PHP_SAPI !== 'cli') {
			// Ein Aufruf über den Webserver endet nach Sekunden, das reicht dafür nicht
			$this->logger->error('Rückholung: braucht Cron über die Kommandozeile', ['app' => Application::APP_ID]);
			return;
		}
		ignore_user_abort(true);
		@set_time_limit(0);
		try {
			$was = self::was($argument);
			if ($was === self::AUFRAEUMEN) {
				$this->rueckholung->aufraeumen();
				return;
			}
			if ($was === self::ZURUECK) {
				$this->rueckholung->zurueck();
				$this->logger->info('Rückholung zurückgenommen', ['app' => Application::APP_ID]);
			} else {
				$trotzSchaden = self::ja($argument, 'trotz_schaden');
				$r = $was === self::FORTSETZEN ? $this->rueckholung->fortsetzen($trotzSchaden) : $this->rueckholung->starten($stand, self::ja($argument, 'alle_abmelden'), $trotzSchaden);
				$this->logger->info('Rückholung abgeschlossen', ['app' => Application::APP_ID, 'luecken' => $r['luecken']]);
				if ($this->nachlauf->upgrade($this->rueckholung->wurzel())) {
					$p = $this->rueckholung->protokoll();
					$p->laden();
					$this->nachlauf->abgleichen($this->rueckholung->wurzel(), $p->texte('abgleichen'));
				} else {
					$this->rueckholung->rettungNennen();
				}
			}
		} catch (\Throwable $e) {
			$this->logger->error('Rückholung fehlgeschlagen', ['app' => Application::APP_ID, 'code' => GanzFehler::kennung($e),
				'stelle' => $e instanceof GanzFehler || $e instanceof DatenbankFehler ? $e->stelle() : $e::class]);
			if (!$this->getauscht()) {
				return;
			}
		}
		// Dieser Prozess kennt noch die alte Datenbank und die alte Konfiguration. Liefe Cron weiter, schriebe er beides
		// durcheinander. Deshalb hier Schluss; der nächste Cron-Lauf beginnt frisch.
		error_clear_last();
		exit(0);
	}

	private static function ja(mixed $argument, string $name): bool {
		return is_array($argument) && ($argument[$name] ?? false) === true;
	}

	private function getauscht(): bool {
		try {
			$p = $this->rueckholung->protokoll();
			$p->laden();
			return !in_array($p->text('zustand'), ['', Umschalter::VORBEREITEN], true);
		} catch (\Throwable) {
			return true;
		}
	}
}
