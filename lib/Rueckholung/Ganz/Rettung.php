<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCP\IL10N;

/**
 * Was rettung.php tut und sagt, je nachdem, wie weit die Rückholung gekommen war. Läuft ohne Nextcloud, deshalb sind die Texte nur englisch.
 *
 * @psalm-api rettung.php
 * @psalm-type Auskunft = array{text: string, ende: int, weiter: bool} weiter = der Rest geht nur mit occ, das jetzt wieder läuft
 */
final class Rettung {
	public function __construct(
		private Protokoll $protokoll,
		private KonfigDatei $konfig,
		private Umschalter $umschalter,
		private string $wurzel,
	) {
	}

	/** Zeile zu einem Schritt des Umschalters, in den Worten von occ; leer = nichts zu sagen */
	public static function schritt(string $schritt): string {
		$text = match ($schritt) {
			'tausch_ordner_0' => 'Swapping files',
			'tausch_datenbank' => 'Swapping the database',
			'zurueck_datenbank' => 'Bringing back the previous database',
			'zurueck_ordner_0' => 'Bringing back the previous files',
			default => null,
		};
		return $text === null ? '' : $text . " …\n";
	}

	/** Dieselben Sätze wie occ, unübersetzt. Der Code dahinter ist für die Suche */
	public static function fehler(GanzFehler|DatenbankFehler $e): string {
		$englisch = new class implements IL10N {
			#[\Override]
			public function t(string $text, $parameters = []): string {
				/** @var array<array-key, string> $werte */
				$werte = is_array($parameters) ? $parameters : [$parameters];
				$satz = vsprintf($text, $werte);
				// Ab Nextcloud 35 verspricht IL10N::t() einen nicht leeren Text
				return $satz === '' ? '?' : $satz;
			}
			#[\Override]
			public function n(string $text_singular, string $text_plural, int $count, array $parameters = []): string {
				/** @var array<array-key, string> $parameters */
				return vsprintf(str_replace('%n', (string)$count, $count === 1 ? $text_singular : $text_plural), $parameters);
			}
			#[\Override]
			public function l(string $type, $data, array $options = []) {
				return false;
			}
			#[\Override]
			public function getLanguageCode(): string {
				return 'en';
			}
			#[\Override]
			public function getLocaleCode(): string {
				return 'en_US';
			}
		};
		return GanzText::fehler($englisch, $e->getMessage(), $e->stelle()) . ' [' . trim($e->getMessage() . ' ' . $e->stelle()) . ']';
	}

	public function occ(string $argumente): string {
		return 'php ' . escapeshellarg($this->wurzel . '/occ') . ' ' . $argumente;
	}

	/** @return Auskunft */
	public function zurueck(): array {
		if (in_array($this->protokoll->text('zustand'), ['', Umschalter::ZURUECKGENOMMEN], true)) {
			return $this->nichtsOffen();
		}
		$bleibt = $this->umschalter->zurueck();
		return self::gut('The previous Nextcloud is back.' . ($bleibt === null ? '' : "\nThe files of the undone restore are still in " . $bleibt . '. Delete the folder when you no longer need it.'));
	}

	/** @return Auskunft */
	public function fortsetzen(): array {
		switch ($this->protokoll->text('zustand')) {
			case Umschalter::ZURUECK:
				return $this->zurueck();
			case Umschalter::VORBEREITEN:
				$this->konfig->wartung(false);
				return ['text' => 'Nothing has been swapped yet. Your Nextcloud is unchanged, and its maintenance mode is off.', 'ende' => 0, 'weiter' => true];
			case Umschalter::BEREIT:
			case Umschalter::UMSCHALTEN:
				$this->umschalter->hin();
				$this->umschalter->beenden();
				return $this->fertig();
			case Umschalter::UMGESCHALTET:
				$this->umschalter->beenden();
				return $this->fertig();
			case Umschalter::FERTIG:
				return self::gut('The restore is already finished. To bring back the state before it, run this command with --zurueck.');
			default:
				return $this->nichtsOffen();
		}
	}

	/** @return Auskunft */
	private function fertig(): array {
		$text = 'The backup is restored.';
		if (($this->protokoll->alles()['upgrade'] ?? false) === true) {
			$text .= "\nThe backup comes from another version. Now run: " . $this->occ('upgrade');
		}
		if ($this->protokoll->texte('abgleichen') !== []) {
			$text .= "\nSome files changed while the backup was made. To make them visible, run: " . $this->occ('files:scan --all');
		}
		return self::gut($text);
	}

	/** @return Auskunft */
	private function nichtsOffen(): array {
		$an = ($this->konfig->lesen()['maintenance'] ?? false) === true;
		return ['text' => 'There is no interrupted restore. Nothing was changed.' . ($an ? "\nMaintenance mode is on. To turn it off, run: " . $this->occ('maintenance:mode --off') : ''), 'ende' => 1, 'weiter' => false];
	}

	/** @return Auskunft */
	private static function gut(string $text): array {
		return ['text' => $text, 'ende' => 0, 'weiter' => false];
	}
}
