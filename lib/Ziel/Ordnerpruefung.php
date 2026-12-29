<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use OCP\IConfig;
use OCP\IL10N;

/**
 * Darf dieser Ordner auf dem Server ein Speicherziel sein?
 *
 * @psalm-api
 */
class Ordnerpruefung {
	private const SYSTEM = ['/proc', '/sys', '/dev', '/boot', '/etc'];

	public function __construct(
		private IConfig $config,
		private IL10N $l,
	) {
	}

	/**
	 * @return string der wirkliche Pfad, ohne Verknüpfungen
	 * @throws ZielFehler mit verständlichem Grund
	 */
	public function pruefen(string $pfad): string {
		if (!str_starts_with($pfad, '/') || str_contains($pfad, "\0")) {
			throw $this->nein($this->l->t('Enter the full path, starting with a slash.'));
		}
		$echt = realpath($pfad);
		if ($echt === false || !is_dir($echt)) {
			throw $this->nein($this->l->t('This folder does not exist, or Nextcloud may not open it.'));
		}
		if ($echt === '/') {
			throw $this->nein($this->l->t('This folder cannot be used as storage.'));
		}
		foreach (self::SYSTEM as $system) {
			if (self::liegtIn($echt, $system)) {
				throw $this->nein($this->l->t('This folder cannot be used as storage.'));
			}
		}
		foreach ($this->nextcloudOrdner() as $ordner) {
			// beide Richtungen: Auch ein Ordner, in dem Nextcloud liegt, mischte Sicherung und Original
			if (self::liegtIn($echt, $ordner) || self::liegtIn($ordner, $echt)) {
				throw $this->nein($this->l->t('This folder belongs to Nextcloud. Choose one outside the data and program folders, best on another drive.'));
			}
		}
		if (!is_writable($echt)) {
			throw $this->nein($this->l->t('Nextcloud may not write to this folder.'));
		}
		return $echt;
	}

	/** Liegt der Ordner auf derselben Platte wie die Daten? Dann hilft die Sicherung nicht, wenn die Platte ausfällt. */
	public function gleichePlatte(string $pfad): bool {
		$ziel = @stat($pfad);
		$daten = @stat($this->datenordner());
		return $ziel !== false && $daten !== false && $ziel['dev'] === $daten['dev'];
	}

	/** @return list<string> */
	private function nextcloudOrdner(): array {
		$ordner = [$this->datenordner(), $this->programmordner()];
		/** @var mixed $apps */
		$apps = $this->config->getSystemValue('apps_paths', []);
		/** @var mixed $eintrag */
		foreach (is_array($apps) ? $apps : [] as $eintrag) {
			if (is_array($eintrag) && isset($eintrag['path']) && is_string($eintrag['path'])) {
				$ordner[] = $eintrag['path'];
			}
		}
		$aus = [];
		foreach ($ordner as $einer) {
			$echt = $einer === '' ? false : realpath($einer);
			if ($echt !== false) {
				$aus[] = $echt;
			}
		}
		return $aus;
	}

	private function datenordner(): string {
		$ordner = $this->config->getSystemValueString('datadirectory');
		return $ordner !== '' ? $ordner : $this->programmordner() . '/data';
	}

	/** Die öffentliche Schnittstelle nennt den Programmordner nicht; OCP\IConfig liegt immer in <ordner>/lib/public. */
	private function programmordner(): string {
		$datei = (new \ReflectionClass(IConfig::class))->getFileName();
		return $datei === false ? '' : dirname($datei, 3);
	}

	private static function liegtIn(string $pfad, string $ordner): bool {
		return $pfad === $ordner || str_starts_with($pfad, rtrim($ordner, '/') . '/');
	}

	private function nein(string $text): ZielFehler {
		return new ZielFehler(ZielFehler::EINSTELLUNG, $text);
	}
}
