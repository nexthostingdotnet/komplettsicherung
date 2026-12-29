<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

use phpseclib3\Net\SFTP;

/** SFTP mit Obergrenze für Auflistungen: phpseclib sammelt sonst Namen, solange der Server welche schickt. */
class BegrenztesSftp extends SFTP {
	/** Reicht für 100.000 Namen in einem Ordner */
	private const HOECHSTENS = 33554432;

	private ?int $rest = null;

	/**
	 * @return array<array-key, mixed>|false
	 * @throws ZielFehler
	 */
	public function auflisten(string $ordner, int $hoechstens = self::HOECHSTENS): array|false {
		$this->rest = $hoechstens;
		try {
			$liste = $this->rawlist($ordner);
			return is_array($liste) ? $liste : false;
		} finally {
			$this->rest = null;
		}
	}

	/**
	 * @param int $client_channel
	 * @param bool $skip_extended
	 * @return mixed
	 */
	#[\Override]
	protected function get_channel_packet($client_channel, $skip_extended = false) {
		/** @var mixed $paket */
		$paket = parent::get_channel_packet($client_channel, $skip_extended);
		if ($this->rest !== null && is_string($paket)) {
			$this->rest -= strlen($paket);
			if ($this->rest < 0) {
				throw new ZielFehler(ZielFehler::SERVER, 'Too many files');
			}
		}
		return $paket;
	}
}
