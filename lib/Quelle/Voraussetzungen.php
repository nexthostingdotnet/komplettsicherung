<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Quelle;

use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCP\IConfig;

/** Was Version 1 nicht kann, lehnt sie ab, statt halb zu sichern. */
class Voraussetzungen {
	/** So viel muss im Arbeitsordner frei sein: drei angefangene Packs und Luft */
	private const PLATZ = 268435456;

	public function __construct(
		private IConfig $config,
		private Nextcloudpfade $pfade,
	) {
	}

	/** @throws LaufFehler */
	public function pruefen(): void {
		foreach (['objectstore', 'objectstore_multibucket'] as $k) {
			/** @var mixed $v */
			$v = $this->config->getSystemValue($k, null);
			if ($v !== null && $v !== [] && $v !== '' && $v !== false) {
				throw new LaufFehler(LaufFehler::OBJEKTSPEICHER);
			}
		}
		if ($this->config->getSystemValueString('dbtype', 'sqlite') === 'oci') {
			throw new LaufFehler(LaufFehler::ORACLE);
		}
		$frei = @disk_free_space($this->pfade->arbeitsordner());
		if ($frei !== false && $frei < self::PLATZ) {
			throw new LaufFehler(LaufFehler::ARBEITSORDNER);
		}
	}
}
