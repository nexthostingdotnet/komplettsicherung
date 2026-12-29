<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\Datenbank\Feld;

/** Was dieser Server der Rückholung vorgibt: Ordner, Versionen, mitgelieferte Apps */
class Server {
	/** @psalm-suppress PossiblyUnusedMethod dieser() ruft ihn; psalm verliert das bei \OC aus den Augen */
	public function __construct(
		public readonly string $daten,
		public readonly string $konfigordner,
		public readonly string $wurzel,
		public readonly string $version,
		public readonly string $appVersion,
		public readonly ?string $apps,
	) {
	}

	/**
	 * @throws GanzFehler
	 * @psalm-suppress UndefinedClass, PossiblyUnusedParam, RedundantCast, RedundantCastGivenDocblockType, MixedInferredReturnType, MixedAssignment, MixedArrayAccess, MixedArgument Nextcloud nennt seine App-Ordner nur hier
	 */
	public static function dieser(string $daten, string $appVersion): self {
		$echt = realpath($daten);
		if ($echt === false || !is_dir($echt) || !is_writable($echt) || (!is_file($echt . '/.ncdata') && !is_file($echt . '/.ocdata'))) {
			throw new GanzFehler(GanzFehler::DATENORDNER);
		}
		$apps = null;
		foreach (\OC::$APPSROOTS as $a) {
			$pfad = realpath((string)$a['path']);
			if ($apps === null && (bool)$a['writable'] && $pfad !== false && is_writable($pfad)) {
				$apps = $pfad;
			}
		}
		return new self($echt, (string)\OC::$configDir, (string)\OC::$SERVERROOT, implode('.', (new \OCP\ServerVersion())->getVersion()), $appVersion, $apps);
	}

	/** @return list<string> Apps, die mit Nextcloud selbst kommen und zu dessen Version gehören */
	public function mitgeliefert(): array {
		$j = Feld::json((string)@file_get_contents($this->wurzel . '/core/shipped.json'));
		$liste = isset($j['shippedApps']) ? Feld::texte($j, 'shippedApps') : [];
		if ($liste === []) {
			throw new GanzFehler(GanzFehler::DATENORDNER, 'shipped.json');
		}
		return $liste;
	}
}
