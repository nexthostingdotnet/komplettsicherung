<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * PostgreSQL: neue Tabellen in einem eigenen Schema mit ihren echten Namen, dann in einer Transaktion umziehen. Indexe,
 * Bedingungen und Zähler ziehen mit ihrer Tabelle um.
 */
final class EinspielortPgsql extends Einspielort {
	#[\Override]
	public function oeffnen(): Verbindung {
		$db = $this->fabrik->neu();
		$db->sitzung(true);
		if (!$this->gibt($db, 'ksn_' . $this->lauf)) {
			if ($db->wert("SELECT has_database_privilege(current_database(), 'CREATE')::int") !== '1') {
				throw new DatenbankFehler(DatenbankFehler::RECHTE, 'create schema');
			}
			$db->ausfuehren('CREATE SCHEMA ' . $db->maskiert('ksn_' . $this->lauf));
		}
		return $db;
	}

	private function gibt(Verbindung $db, string $schema): bool {
		return $db->wert('SELECT 1 FROM pg_namespace WHERE nspname = ?', [$schema]) !== null;
	}

	#[\Override]
	public function ort(Verbindung $db, string $tabelle): string {
		return $db->maskiert('ksn_' . $this->lauf) . '.' . $db->maskiert($this->fabrik->praefix() . $tabelle);
	}

	#[\Override]
	public function umschalten(array $fremdNeu): void {
		$db = $this->fabrik->neu();
		if ($this->gibt($db, 'ksn_' . $this->lauf)) {
			$this->umziehen($db, $this->alt, 'ksa_' . $this->lauf, $this->neu, 'ksn_' . $this->lauf);
		}
		$db->schliessen();
	}

	#[\Override]
	public function zurueck(array $fremdAlt): void {
		$db = $this->fabrik->neu();
		if ($this->gibt($db, 'ksa_' . $this->lauf)) {
			// Was nach dem Umschalten verschwunden oder dazugekommen ist, etwa durch „occ upgrade“, darf nicht im Weg stehen
			$da = array_column($db->zeilen('SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema()'), 'name');
			$weg = array_filter(array_unique([...$this->neu, ...$this->alt]), fn (string $t): bool => in_array($this->fabrik->praefix() . $t, $da, true));
			$this->umziehen($db, array_values($weg), 'ksn_' . $this->lauf, $this->alt, 'ksa_' . $this->lauf);
		}
		$db->ausfuehren('DROP SCHEMA IF EXISTS ' . $db->maskiert('ksn_' . $this->lauf) . ' CASCADE');
		$db->schliessen();
	}

	/**
	 * In einer Transaktion: $weg aus dem Schema der Nextcloud nach $nach, dann $her aus $aus an ihre Stelle
	 *
	 * @param list<string> $weg
	 * @param list<string> $her
	 */
	private function umziehen(Verbindung $db, array $weg, string $nach, array $her, string $aus): void {
		$haupt = $db->wert('SELECT current_schema()') ?? 'public';
		$p = $this->fabrik->praefix();
		$db->ausfuehren('BEGIN');
		try {
			$db->ausfuehren("SET LOCAL lock_timeout = '60s'");
			$db->ausfuehren('CREATE SCHEMA ' . $db->maskiert($nach));
			// Zähler, die keiner Spalte gehören, blieben sonst liegen und stünden den neuen im Weg
			foreach ($db->zeilen("SELECT s.relname AS zaehler, c.relname AS tabelle, a.attname AS spalte
				FROM pg_class s JOIN pg_depend d ON d.refobjid = s.oid AND d.classid = 'pg_attrdef'::regclass
				JOIN pg_attrdef f ON f.oid = d.objid JOIN pg_class c ON c.oid = f.adrelid
				JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = f.adnum
				JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema() AND s.relnamespace = n.oid
				WHERE s.relkind = 'S' AND NOT EXISTS (SELECT 1 FROM pg_depend b WHERE b.classid = 'pg_class'::regclass AND b.objid = s.oid AND b.deptype IN ('a', 'i'))") as $z) {
				if (in_array(substr(Feld::text($z, 'tabelle'), strlen($p)), $weg, true)) {
					$db->ausfuehren('ALTER SEQUENCE ' . $db->maskiert(Feld::text($z, 'zaehler')) . ' OWNED BY '
						. $db->maskiert(Feld::text($z, 'tabelle')) . '.' . $db->maskiert(Feld::text($z, 'spalte')));
				}
			}
			foreach ([[$weg, $haupt, $nach], [$her, $aus, $haupt]] as [$liste, $von, $ziel]) {
				foreach ($liste as $t) {
					$db->ausfuehren('ALTER TABLE ' . $db->maskiert($von) . '.' . $db->maskiert($p . $t) . ' SET SCHEMA ' . $db->maskiert($ziel), [], $t);
				}
			}
			$db->ausfuehren('DROP SCHEMA ' . $db->maskiert($aus));
			$db->ausfuehren('COMMIT');
		} catch (DatenbankFehler $e) {
			$db->verwerfen();
			throw $e;
		}
	}

	#[\Override]
	public function kopieLoeschen(): void {
		$db = $this->fabrik->neu();
		$db->ausfuehren('DROP SCHEMA IF EXISTS ' . $db->maskiert('ksa_' . $this->lauf) . ' CASCADE');
		$db->schliessen();
	}
}
