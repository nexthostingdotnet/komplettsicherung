<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/**
 * config.php dieses Servers lesen und schreiben, ohne die Zwischenspeicher von Nextcloud: Nach dem Umschalten gehört die
 * Datei schon zur zurückgeholten Nextcloud, der laufende Prozess kennt aber noch die alten Werte.
 */
final class KonfigDatei {
	public function __construct(
		private string $ordner,
	) {
	}

	public function pfad(): string {
		return rtrim($this->ordner, '/') . '/config.php';
	}

	/** @return array<string, mixed> nur config.php, ohne weitere *.config.php */
	public function lesen(): array {
		$CONFIG = [];
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($this->pfad(), true);
		}
		/** @psalm-suppress UnresolvableInclude Datei dieses Servers, nicht aus der Sicherung */
		include $this->pfad();
		/** @psalm-suppress RedundantCondition, TypeDoesNotContainType die Datei setzt $CONFIG */
		if (!is_array($CONFIG) || $CONFIG === []) {
			throw new GanzFehler(GanzFehler::KONFIG_INHALT);
		}
		/** @var array<string, mixed> $CONFIG */
		return $CONFIG;
	}

	/**
	 * Schlüssel, die weitere Dateien im Ordner oder Umgebungsvariablen festlegen. Sie gewinnen immer gegen config.php.
	 *
	 * @return array<string, mixed>
	 */
	public function vorgaben(): array {
		$aus = [];
		$dateien = glob(rtrim($this->ordner, '/') . '/*.config.php');
		foreach ($dateien === false ? [] : $dateien as $datei) {
			$CONFIG = [];
			/** @psalm-suppress UnresolvableInclude Datei dieses Servers, nicht aus der Sicherung */
			include $datei;
			/** @psalm-suppress RedundantCondition, TypeDoesNotContainType die Datei setzt $CONFIG */
			if (is_array($CONFIG)) {
				/** @var array<string, mixed> $CONFIG */
				$aus = array_merge($aus, $CONFIG);
			}
		}
		foreach (getenv() as $k => $w) {
			if (str_starts_with($k, 'NC_') && $k !== 'NC_maintenance') {
				$aus[substr($k, 3)] = $w;
			}
		}
		return $aus;
	}

	public function schreibbar(): bool {
		return is_writable($this->pfad());
	}

	/** @param array<string, mixed> $werte nur Skalare und Listen */
	public static function text(array $werte): string {
		return "<?php\n\$CONFIG = " . var_export($werte, true) . ";\n";
	}

	/** Schreibt die Datei in einem Zug; wo der Ordner gesperrt ist, an Ort und Stelle */
	public function schreiben(string $text): void {
		$pfad = $this->pfad();
		$rechte = @fileperms($pfad);
		$rechte = $rechte === false ? 0640 : $rechte & 0777;
		if (is_writable(dirname($pfad)) && !is_link($pfad)) {
			$neu = $pfad . '.komplettsicherung';
			$f = @fopen($neu, 'w');
			if ($f !== false) {
				@chmod($neu, $rechte);
				$ok = fwrite($f, $text) === strlen($text) && fflush($f) && fsync($f);
				fclose($f);
				if ($ok && rename($neu, $pfad)) {
					$this->auffrischen();
					return;
				}
				@unlink($neu);
			}
		}
		// Eingehängte Einzeldatei (Docker): Umbenennen geht dort nicht
		$f = @fopen($pfad, 'c');
		if ($f === false || !flock($f, LOCK_EX) || !ftruncate($f, 0) || fwrite($f, $text) !== strlen($text) || !fflush($f) || !fsync($f)) {
			throw new GanzFehler(GanzFehler::KONFIG_SCHREIBEN);
		}
		fclose($f);
		$this->auffrischen();
	}

	private function auffrischen(): void {
		clearstatcache();
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($this->pfad(), true);
		}
	}

	/** Wartungsmodus setzen, alles andere bleibt */
	public function wartung(bool $an): void {
		$k = $this->lesen();
		if (($k['maintenance'] ?? false) !== $an) {
			$k['maintenance'] = $an;
			$this->schreiben(self::text($k));
		}
	}
}
