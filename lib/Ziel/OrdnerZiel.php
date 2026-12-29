<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IL10N;

/**
 * Ordner auf diesem Server, etwa eine zweite Platte oder eine eingehängte Freigabe. Der Ordner selbst wird nie angelegt: Fehlt er,
 * ist die Platte nicht eingehängt, und die Sicherung landete sonst unbemerkt auf der Systemplatte.
 */
final class OrdnerZiel extends Baumziel {
	private const STUECK = 1048576;

	/** letzte Meldung von PHP, siehe still() */
	private string $meldung = '';

	public function __construct(
		private IL10N $l,
		string $pfad,
	) {
		parent::__construct($pfad);
	}

	#[\Override]
	public function lesen(string $name): string {
		$pfad = $this->geprueft($name);
		$groesse = $this->dateigroesse($pfad);
		if ($groesse > CurlFehler::MAX_LESEN) {
			throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The file is larger than allowed.'));
		}
		return $this->teil($pfad, 0, $groesse);
	}

	#[\Override]
	public function lesenTeil(string $name, int $ab, int $laenge): string {
		return $this->teil($this->geprueft($name), $ab, $laenge);
	}

	#[\Override]
	public function groesse(string $name): ?int {
		$pfad = $this->geprueft($name);
		$this->wurzelPruefen();
		clearstatcache(true, $pfad);
		return is_file($pfad) ? $this->dateigroesse($pfad) : null;
	}

	#[\Override]
	public function platz(): array {
		$this->wurzelPruefen();
		$gesamt = @disk_total_space($this->wurzel());
		$frei = @disk_free_space($this->wurzel());
		return $gesamt === false || $frei === false
			? ['belegt' => null, 'gesamt' => null]
			: ['belegt' => (int)($gesamt - $frei), 'gesamt' => (int)$gesamt];
	}

	#[\Override]
	public function schliessen(): void {
	}

	#[\Override]
	protected function eintraege(string $ordner): iterable {
		$this->wurzelPruefen();
		if (!is_dir($ordner)) {
			return;
		}
		// Kein opendir mit finally: Im Webserver mit opcache lief finally auch, wenn wurzelPruefen() schon geworfen hatte, und
		// closedir(null) verdeckte den wahren Fehler.
		$namen = $this->still(static fn () => scandir($ordner, SCANDIR_SORT_NONE));
		if ($namen === false) {
			throw $this->fehler();
		}
		foreach ($namen as $name) {
			$pfad = $ordner . '/' . $name;
			if ($name === '.' || $name === '..' || is_link($pfad)) {
				continue;
			}
			$werte = @lstat($pfad);
			// zwischen Auflisten und Nachsehen gelöscht
			if ($werte === false) {
				continue;
			}
			$ist = $werte['mode'] & 0170000;
			if ($ist === 0040000 || $ist === 0100000) {
				yield ['name' => $name, 'ordner' => $ist === 0040000, 'groesse' => $werte['size'], 'zeit' => $werte['mtime']];
			}
		}
	}

	#[\Override]
	protected function ablegen(string $pfad, #[\SensitiveParameter] string $inhalt): void {
		$griff = $this->still(static fn () => fopen($pfad, 'xb'));
		if ($griff === false) {
			throw $this->fehler();
		}
		@chmod($pfad, 0600);
		$ab = 0;
		$gesamt = strlen($inhalt);
		while ($ab < $gesamt) {
			$n = $this->still(static fn () => fwrite($griff, substr($inhalt, $ab, self::STUECK)));
			if ($n === false || $n === 0) {
				$fehler = $this->fehler();
				@fclose($griff);
				throw $fehler;
			}
			$ab += $n;
		}
		// Erst wenn die Platte es wirklich hat, bekommt die Datei ihren Namen
		$gut = @fflush($griff) && @fsync($griff);
		@fclose($griff);
		if (!$gut) {
			// Manche Netzlaufwerke kennen fsync nicht; dann zählt, ob die Datei wirklich so da steht
			$frei = @disk_free_space(dirname($pfad));
			if ($frei !== false && $frei < self::STUECK) {
				throw new ZielFehler(ZielFehler::VOLL);
			}
			if (@hash_file('sha256', $pfad) !== hash('sha256', $inhalt)) {
				throw new ZielFehler(ZielFehler::SERVER, $this->l->t('The server did not store the file completely.'));
			}
		}
	}

	#[\Override]
	protected function umbenennen(string $von, string $nach): void {
		if (!$this->still(static fn () => rename($von, $nach))) {
			throw $this->fehler();
		}
	}

	#[\Override]
	protected function entfernen(string $pfad): void {
		$this->wurzelPruefen();
		if (!$this->still(static fn () => unlink($pfad))) {
			$fehler = $this->fehler();
			clearstatcache(true, $pfad);
			if (file_exists($pfad) || is_link($pfad)) {
				throw $fehler;
			}
		}
	}

	#[\Override]
	protected function ordnerDa(string $ordner): bool {
		clearstatcache(true, $ordner);
		return is_dir($ordner);
	}

	#[\Override]
	protected function ordnerAnlegen(string $ordner): void {
		$this->wurzelPruefen();
		if (!$this->still(static fn () => mkdir($ordner, 0700))) {
			throw $this->fehler();
		}
	}

	private function wurzelPruefen(): void {
		if (!$this->ordnerDa($this->wurzel())) {
			throw new ZielFehler(ZielFehler::FEHLT, $this->l->t('The backup folder does not exist. Is the drive connected?'));
		}
	}

	private function dateigroesse(string $pfad): int {
		clearstatcache(true, $pfad);
		$groesse = $this->still(static fn () => filesize($pfad));
		if ($groesse === false) {
			throw file_exists($pfad) ? $this->fehler() : new ZielFehler(ZielFehler::FEHLT);
		}
		return $groesse;
	}

	private function teil(string $pfad, int $ab, int $laenge): string {
		if ($laenge <= 0) {
			return '';
		}
		$this->wurzelPruefen();
		$inhalt = $this->still(static fn () => file_get_contents($pfad, false, null, $ab, $laenge));
		return $inhalt === false ? throw $this->fehler() : Teilstueck::pruefen($inhalt, $laenge, $this->l);
	}

	/**
	 * Meldung von PHP auffangen. „@“ mit error_get_last() reicht nicht: Nextcloud setzt einen eigenen Fehlerhandler, danach
	 * bleibt error_get_last() leer.
	 *
	 * @template T
	 * @param \Closure(): T $tun
	 * @return T
	 */
	private function still(\Closure $tun): mixed {
		$this->meldung = '';
		set_error_handler(function (int $_art, string $text): bool {
			$this->meldung = $text;
			return true;
		});
		try {
			return $tun();
		} finally {
			restore_error_handler();
		}
	}

	private function fehler(): ZielFehler {
		// PHP-Meldungen nennen vorn die Funktion samt Pfad; der Grund steht hinter dem letzten Doppelpunkt
		$ab = strrpos($this->meldung, ': ');
		$text = Servertext::saeubern($ab === false ? $this->meldung : substr($this->meldung, $ab + 2));
		$code = match (true) {
			Servertext::klingtVoll($text) => ZielFehler::VOLL,
			preg_match('/permission denied|not permitted|read-only/i', $text) === 1 => ZielFehler::RECHTE,
			stripos($text, 'no such file') !== false => ZielFehler::FEHLT,
			default => ZielFehler::SERVER,
		};
		return new ZielFehler($code, $text);
	}
}
