<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ziel;

/** Antwort eines HTTP-Speichers (S3, WebDAV). */
final class HttpAntwort {
	/** @param \Closure(string): string $kopf */
	public function __construct(
		public readonly int $status,
		public readonly string $inhalt,
		private \Closure $kopf,
	) {
	}

	public function kopf(string $name): string {
		return ($this->kopf)($name);
	}

	public function erfolg(): bool {
		return $this->status >= 200 && $this->status < 300;
	}
}
