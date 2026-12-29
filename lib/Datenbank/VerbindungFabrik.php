<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCP\IConfig;
use Psr\Container\ContainerInterface;

/** Öffnet eigene Verbindungen zur Datenbank der Nextcloud mit deren Einstellungen (Socket, TLS, Port, Optionen). */
class VerbindungFabrik {
	private const ARTEN = ['mysql' => Verbindung::MYSQL, 'pgsql' => Verbindung::PGSQL, 'sqlite' => Verbindung::SQLITE, 'sqlite3' => Verbindung::SQLITE];

	/** @psalm-api */
	public function __construct(
		private ContainerInterface $container,
		private IConfig $config,
	) {
	}

	/**
	 * Kann diese Nextcloud gesichert und ersetzt werden? Oracle, eine aufgeteilte Datenbank und Objektspeicher als
	 * Hauptspeicher unterstützt Version 1 nicht.
	 *
	 * @throws DatenbankFehler
	 */
	public function pruefen(): void {
		if (!isset(self::ARTEN[$this->config->getSystemValueString('dbtype', 'sqlite')])) {
			throw new DatenbankFehler(DatenbankFehler::ART, 'dbtype');
		}
		if ($this->config->getSystemValue('dbsharding', []) !== []) {
			throw new DatenbankFehler(DatenbankFehler::ART, 'dbsharding');
		}
		foreach (['objectstore', 'objectstore_multibucket'] as $k) {
			if ($this->config->getSystemValue($k, null) !== null) {
				throw new DatenbankFehler(DatenbankFehler::OBJEKTSPEICHER, $k);
			}
		}
	}

	/** @return Verbindung::* */
	public function art(): string {
		return self::ARTEN[$this->config->getSystemValueString('dbtype', 'sqlite')] ?? throw new DatenbankFehler(DatenbankFehler::ART, 'dbtype');
	}

	public function praefix(): string {
		return $this->config->getSystemValueString('dbtableprefix', 'oc_');
	}

	/** Pfad der SQLite-Datei, leer bei anderen Arten */
	public function datei(): string {
		if ($this->art() !== Verbindung::SQLITE) {
			return '';
		}
		$ordner = $this->config->getSystemValueString('datadirectory');
		return rtrim($ordner, '/') . '/' . $this->config->getSystemValueString('dbname', 'owncloud') . '.db';
	}

	/** Immer zum Hauptserver, nie zu einer Lesekopie, und nie die von PHP wiederverwendete Verbindung */
	public function neu(): Verbindung {
		$this->pruefen();
		try {
			/**
			 * Nextclouds eigene Fabrik kennt alle Einstellungen zu TLS, Socket und Treiber. OCP bietet keine zweite Verbindung.
			 *
			 * @psalm-suppress MixedAssignment, MixedMethodCall
			 */
			$v = $this->container->get('OC\DB\ConnectionFactory')
				->getConnection($this->config->getSystemValueString('dbtype', 'sqlite'), ['persistent' => false]);
			/** @psalm-suppress MixedMethodCall */
			$v->ensureConnectedToPrimary();
			/** @psalm-suppress MixedAssignment, MixedMethodCall */
			$pdo = $v->getNativeConnection();
			// Die Hülle verweist im Kreis auf sich selbst und hielte die Verbindung sonst offen
			/** @psalm-suppress MixedMethodCall */
			$v->close();
		} catch (DatenbankFehler $e) {
			throw $e;
		} catch (\Throwable) {
			// Meldung nicht weitergeben: Sie kann Nutzername und Server nennen
			throw new DatenbankFehler(DatenbankFehler::ABFRAGE, 'verbinden');
		}
		if (!$pdo instanceof \PDO) {
			throw new DatenbankFehler(DatenbankFehler::ART, 'treiber');
		}
		return new Verbindung($pdo, $this->art(), $this->praefix());
	}
}
