<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Eigene, zweite Verbindung zur Datenbank der Nextcloud. Eine eigene, weil der Dump in einer lang offenen
 * Lesetransaktion läuft, während die Ablage über die normale Verbindung ihren Stand festschreibt.
 *
 * Alle Befehle laufen als einzelne, vorbereitete Anweisung (nie mehrere auf einmal), Werte immer gebunden.
 */
class Verbindung {
	public const MYSQL = 'mysql';
	public const PGSQL = 'pgsql';
	public const SQLITE = 'sqlite';

	/**
	 * @param self::* $art
	 */
	public function __construct(
		private ?\PDO $pdo,
		public readonly string $art,
		public readonly string $praefix,
	) {
		if ($pdo !== null) {
			$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
			$pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, false);
			if ($art !== self::SQLITE) {
				$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
			}
		}
	}

	public static function sqliteDatei(string $datei, string $praefix): self {
		try {
			return new self(new \PDO('sqlite:' . $datei), self::SQLITE, $praefix);
		} catch (\PDOException $e) {
			throw self::fehler($e, 'sqlite');
		}
	}

	/** Verbindung schließen; danach ist das Objekt nicht mehr benutzbar */
	public function schliessen(): void {
		$this->pdo = null;
	}

	private function pdo(): \PDO {
		return $this->pdo ?? throw new DatenbankFehler(DatenbankFehler::ABFRAGE, 'geschlossen');
	}

	/** Fehler der Datenbank ohne deren Text (der enthält Werte) */
	public static function fehler(\PDOException $e, string $wo): DatenbankFehler {
		$info = $e->errorInfo ?? [];
		$nr = trim((string)($info[0] ?? $e->getCode()) . '/' . (string)($info[1] ?? ''), '/');
		$code = match (true) {
			in_array($nr, ['42000/1142', '42000/1044', '42501/7'], true) => DatenbankFehler::RECHTE,
			in_array((int)($info[1] ?? 0), [1153, 1301], true) => DatenbankFehler::ZEILE_ZU_GROSS,
			(int)($info[1] ?? 0) === 1412 => DatenbankFehler::SCHEMA_WECHSELT,
			$nr === 'HY000/5' || $nr === 'HY000/6' => DatenbankFehler::BENUTZT,
			default => DatenbankFehler::ABFRAGE,
		};
		return new DatenbankFehler($code, trim($wo . ' ' . $nr));
	}

	/**
	 * @param list<int|string|null> $werte
	 */
	public function anfrage(string $sql, array $werte = [], string $wo = ''): \PDOStatement {
		try {
			$s = $this->pdo()->prepare($sql);
			foreach ($werte as $i => $w) {
				$s->bindValue($i + 1, $w, match (true) {
					$w === null => \PDO::PARAM_NULL,
					is_int($w) => \PDO::PARAM_INT,
					default => \PDO::PARAM_STR,
				});
			}
			$s->execute();
			return $s;
		} catch (\PDOException $e) {
			throw self::fehler($e, $wo);
		}
	}

	public function vorbereiten(string $sql, string $wo = ''): \PDOStatement {
		try {
			return $this->pdo()->prepare($sql);
		} catch (\PDOException $e) {
			throw self::fehler($e, $wo);
		}
	}

	/**
	 * @param list<int|string|null> $werte
	 */
	public function ausfuehren(string $sql, array $werte = [], string $wo = ''): void {
		$this->anfrage($sql, $werte, $wo)->closeCursor();
	}

	/**
	 * Alle Zeilen; Spaltennamen klein geschrieben (MySQL 8 liefert sie aus information_schema groß)
	 *
	 * @param list<int|string|null> $werte
	 * @return list<array<string, mixed>>
	 */
	public function zeilen(string $sql, array $werte = [], string $wo = ''): array {
		$s = $this->anfrage($sql, $werte, $wo);
		$aus = [];
		try {
			/** @var mixed $z */
			$z = $s->fetch(\PDO::FETCH_ASSOC);
			while (is_array($z)) {
				$zeile = [];
				/** @var mixed $w */
				foreach ($z as $k => $w) {
					/** @psalm-suppress MixedAssignment */
					$zeile[strtolower((string)$k)] = $w;
				}
				$aus[] = $zeile;
				/** @var mixed $z */
				$z = $s->fetch(\PDO::FETCH_ASSOC);
			}
			$s->closeCursor();
		} catch (\PDOException $e) {
			throw self::fehler($e, $wo);
		}
		return $aus;
	}

	/**
	 * Erste Spalte der ersten Zeile als Text, null = keine Zeile oder NULL
	 *
	 * @param list<int|string|null> $werte
	 */
	public function wert(string $sql, array $werte = [], string $wo = ''): ?string {
		$z = $this->zeilen($sql, $werte, $wo)[0] ?? [null];
		/** @var mixed $w */
		$w = reset($z);
		return is_float($w) ? Dezimalzahl::kurz($w) : (is_scalar($w) ? (string)(is_bool($w) ? (int)$w : $w) : null);
	}

	/** Name sicher in Anführungszeichen. Namen mit Sonderzeichen sind schon vorher abgelehnt. */
	public function maskiert(string $name): string {
		Name::pruefen($name);
		return $this->art === self::MYSQL ? '`' . $name . '`' : '"' . $name . '"';
	}

	/**
	 * SQLite liest Gleitkommazahlen aus Text nicht immer genau, und PDO kann sie nur als Text binden. Diese Funktion gibt
	 * SQLite die acht Bytes unverändert.
	 */
	public function gleitgenau(): void {
		if ($this->art === self::SQLITE) {
			$this->pdo()->sqliteCreateFunction('ks_zahl', static function (mixed $w): mixed {
				if (is_string($w) && strlen($w) === 11 && str_starts_with($w, Dezimalzahl::KENNZEICHEN)) {
					/** @var array{1: float} $f */
					$f = unpack('E', $w, 3);
					return $f[1];
				}
				return $w;
			}, 1);
		}
	}

	/** Gleitkommazahl zum Binden an „ks_zahl(?)“ */
	public static function gleit(float $f): string {
		return Dezimalzahl::KENNZEICHEN . pack('E', $f);
	}

	/** Text als SQL-Literal, nur für Vorgabewerte und Kommentare in CREATE TABLE (dort sind keine Parameter erlaubt) */
	public function literal(string $text): string {
		if (str_contains($text, "\0")) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'vorgabe');
		}
		$q = $this->pdo()->quote($text);
		if (!is_string($q)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'vorgabe');
		}
		return $q;
	}

	/** Ergebnisse von MySQL Zeile für Zeile holen, statt ganze Tabellen in den Speicher */
	public function ungepuffert(bool $an): void {
		if ($this->art === self::MYSQL) {
			$this->pdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, !$an);
		}
	}

	public function beginnen(): void {
		$this->ausfuehren(match ($this->art) {
			self::MYSQL => 'START TRANSACTION',
			default => 'BEGIN',
		});
	}

	public function festschreiben(): void {
		$this->ausfuehren('COMMIT');
	}

	public function verwerfen(): void {
		try {
			$this->ausfuehren('ROLLBACK');
		} catch (DatenbankFehler) {
			// keine Transaktion offen
		}
	}

	/** Einstellungen der Sitzung, damit Werte überall gleich aussehen */
	public function sitzung(bool $schreibend): void {
		if ($this->art === self::MYSQL) {
			$this->ausfuehren('SET NAMES utf8mb4');
			$this->ausfuehren("SET SESSION time_zone = '+00:00'");
			$this->ausfuehren("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_AUTO_VALUE_ON_ZERO'");
			// Zwischen zwei Seiten kann der Speicher am Ziel minutenlang bremsen
			$this->ausfuehren('SET SESSION wait_timeout = 28800');
			$this->ausfuehren('SET SESSION net_write_timeout = 3600');
			if ($schreibend) {
				$this->ausfuehren('SET SESSION foreign_key_checks = 0');
				$this->ausfuehren('SET SESSION unique_checks = 0');
			}
		} elseif ($this->art === self::PGSQL) {
			$this->ausfuehren("SET TIME ZONE 'UTC'");
			$this->ausfuehren("SET datestyle = 'ISO, YMD'");
			$this->ausfuehren("SET intervalstyle = 'postgres'");
			$this->ausfuehren('SET extra_float_digits = 3');
			$this->ausfuehren('SET statement_timeout = 0');
			$this->ausfuehren('SET idle_in_transaction_session_timeout = 0');
			$this->ausfuehren("SET client_encoding = 'UTF8'");
			// Der Typ „money“ steht sonst in der Schreibweise des Servers da
			$this->ausfuehren("SET lc_monetary = 'C'");
		}
	}

	/** MariaDB statt MySQL? */
	public function maria(): bool {
		return $this->art === self::MYSQL && str_contains(strtolower($this->wert('SELECT VERSION()') ?? ''), 'mariadb');
	}

	public function version(): string {
		return substr($this->wert($this->art === self::SQLITE ? 'SELECT sqlite_version()' : 'SELECT version()') ?? '', 0, 120);
	}
}
