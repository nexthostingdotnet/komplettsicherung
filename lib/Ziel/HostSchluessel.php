<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Öffentlicher Schlüssel eines SFTP-Servers. Gespeichert wird er ganz, gezeigt der Fingerabdruck wie bei ssh. */
final class HostSchluessel {
	private const VERFAHREN = [
		'ssh-ed25519' => ['ssh-ed25519'],
		'ecdsa-sha2-nistp256' => ['ecdsa-sha2-nistp256'],
		'ecdsa-sha2-nistp384' => ['ecdsa-sha2-nistp384'],
		'ecdsa-sha2-nistp521' => ['ecdsa-sha2-nistp521'],
		'ssh-rsa' => ['rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa'],
	];

	private function __construct(
		private string $art,
		private string $daten,
	) {
	}

	/** Liest „art base64“; die Art kommt aus dem Schlüssel selbst (davor kann auch das Signaturverfahren stehen). */
	public static function lesen(string $text): ?self {
		$teile = explode(' ', trim($text));
		$daten = isset($teile[1]) ? base64_decode($teile[1], true) : false;
		if ($daten === false || strlen($daten) < 8) {
			return null;
		}
		$laenge = (ord($daten[0]) << 24) | (ord($daten[1]) << 16) | (ord($daten[2]) << 8) | ord($daten[3]);
		$art = substr($daten, 4, min($laenge, 64));
		return isset(self::VERFAHREN[$art]) ? new self($art, $daten) : null;
	}

	/** @return list<string> Verfahren, mit denen der Server genau diese Schlüsselart vorzeigt */
	public function verfahren(): array {
		return self::VERFAHREN[$this->art] ?? [];
	}

	public function art(): string {
		return $this->art;
	}

	public function text(): string {
		return $this->art . ' ' . base64_encode($this->daten);
	}

	public function fingerabdruck(): string {
		return 'SHA256:' . rtrim(base64_encode(hash('sha256', $this->daten, true)), '=');
	}

	public function gleich(self $anderer): bool {
		return hash_equals($this->daten, $anderer->daten);
	}
}
