<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/**
 * Nur für Tests: ein Ordner neben dem Datenverzeichnis als Speicherziel. Wird von einspielen.sh in die Testinstanz gelegt.
 * Steht in der Datei „langsam“ daneben eine Zahl, wartet jedes Schreiben und Löschen so viele Millisekunden. Gibt es daneben
 * „papierkorb-voll“, lehnt das Ziel Löschen und Überschreiben ab.
 */
class ZielFabrik implements ZielQuelle, Speicherziel {
	private string $ordner;

	public function __construct(\OCP\IConfig $config) {
		$this->ordner = dirname($config->getSystemValueString('datadirectory')) . '/ziel';
	}

	public function oeffnen(): Speicherziel {
		return $this;
	}

	private function pfad(string $name): string {
		if (preg_match('#\A[a-zA-Z0-9_-][a-zA-Z0-9._-]*(/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*\z#', $name) !== 1) {
			throw new ZielFehler(ZielFehler::EINSTELLUNG, 'Name');
		}
		return $this->ordner . '/' . $name;
	}

	private function bremse(string $pfad): void {
		if (is_file($pfad) && is_file(dirname($this->ordner) . '/papierkorb-voll')) {
			throw new ZielFehler(ZielFehler::VOLL, 'InsufficientStorage');
		}
		$ms = (int)@file_get_contents(dirname($this->ordner) . '/langsam');
		if ($ms > 0) {
			usleep($ms * 1000);
		}
	}

	public function schreiben(string $name, string $inhalt): void {
		$p = $this->pfad($name);
		if (!is_dir(dirname($p)) && !@mkdir(dirname($p), 0700, true) && !is_dir(dirname($p))) {
			throw new ZielFehler(ZielFehler::RECHTE);
		}
		$this->bremse($p);
		if (file_put_contents($p . '.teil', $inhalt) !== strlen($inhalt) || !rename($p . '.teil', $p)) {
			throw new ZielFehler(ZielFehler::VOLL);
		}
	}

	public function lesen(string $name): string {
		$p = $this->pfad($name);
		return is_file($p) ? (string)file_get_contents($p) : throw new ZielFehler(ZielFehler::FEHLT);
	}

	public function lesenTeil(string $name, int $ab, int $laenge): string {
		$p = $this->pfad($name);
		$t = is_file($p) ? (string)file_get_contents($p, false, null, $ab, $laenge) : '';
		return strlen($t) === $laenge ? $t : throw new ZielFehler(ZielFehler::FEHLT);
	}

	public function groesse(string $name): ?int {
		$p = $this->pfad($name);
		clearstatcache(true, $p);
		return is_file($p) ? (int)filesize($p) : null;
	}

	public function auflisten(string $ordner): \Generator {
		$p = $this->pfad($ordner);
		if (!is_dir($p)) {
			return;
		}
		/** @var \SplFileInfo $f */
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($p, \FilesystemIterator::SKIP_DOTS)) as $f) {
			if ($f->isFile() && !str_ends_with($f->getFilename(), '.teil')) {
				yield substr($f->getPathname(), strlen($this->ordner) + 1) => (int)$f->getSize();
			}
		}
	}

	public function loeschen(string $name): void {
		$this->bremse($this->pfad($name));
		@unlink($this->pfad($name));
	}

	public function platz(): array {
		return ['belegt' => null, 'gesamt' => null];
	}

	public function schliessen(): void {
	}
}
