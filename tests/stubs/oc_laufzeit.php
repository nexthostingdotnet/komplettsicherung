<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Laufzeit-Stub (nur Unit-Tests) für die Pfade, die Nextcloud in \OC hält.
if (!class_exists('OC')) {
	class OC {
		public static string $SERVERROOT = '';
		public static string $configDir = '';
		/** @var array<array-key, array{path: string, url: string, writable: bool}> */
		public static array $APPSROOTS = [];
	}
}
