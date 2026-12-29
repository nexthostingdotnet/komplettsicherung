<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * MySQL und MariaDB: neue Tabellen unter Hilfsnamen in derselben Datenbank (mehr darf der Datenbanknutzer meist nicht),
 * dann ein einziges RENAME TABLE für alle.
 */
final class EinspielortMysql extends Einspielort {
	#[\Override]
	public function oeffnen(): Verbindung {
		$db = $this->fabrik->neu();
		$db->sitzung(true);
		return $db;
	}

	#[\Override]
	public function ort(Verbindung $db, string $tabelle): string {
		return $db->maskiert($this->neuName($tabelle));
	}

	#[\Override]
	public function name(string $tabelle): string {
		return $this->neuName($tabelle);
	}

	private function neuName(string $tabelle): string {
		return 'ksn_' . $this->lauf . '_' . (string)array_search($tabelle, $this->neu, true);
	}

	private function altName(string $tabelle): string {
		return 'ksa_' . $this->lauf . '_' . (string)array_search($tabelle, $this->alt, true);
	}

	#[\Override]
	public function fremdschluesselDanach(): bool {
		return true;
	}

	/** @return array<string, true> */
	private function vorhanden(Verbindung $db): array {
		$aus = [];
		foreach ($db->zeilen('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()') as $z) {
			$aus[Feld::text($z, 'name')] = true;
		}
		return $aus;
	}

	/** @param list<array{string, string}> $paare */
	private function umbenennen(Verbindung $db, array $paare): void {
		if ($paare !== []) {
			$db->ausfuehren('SET SESSION lock_wait_timeout = 60');
			$db->ausfuehren('RENAME TABLE ' . implode(', ', array_map(
				static fn (array $p): string => $db->maskiert($p[0]) . ' TO ' . $db->maskiert($p[1]), $paare)), [], 'umschalten');
		}
	}

	#[\Override]
	public function umschalten(array $fremdNeu): void {
		$db = $this->fabrik->neu();
		$db->sitzung(false);
		$da = $this->vorhanden($db);
		$paare = [];
		foreach ($this->alt as $t) {
			$voll = $this->fabrik->praefix() . $t;
			if (isset($da[$voll]) && !isset($da[$this->altName($t)])) {
				$paare[] = [$voll, $this->altName($t)];
			}
		}
		foreach ($this->neu as $t) {
			if (isset($da[$this->neuName($t)])) {
				$paare[] = [$this->neuName($t), $this->fabrik->praefix() . $t];
			}
		}
		$this->umbenennen($db, $paare);
		$this->fremdWeg($db, 'ksa_' . $this->lauf . '_');
		$this->fremdDazu($db, $fremdNeu);
		$db->schliessen();
	}

	/** Fremdschlüssel aller Tabellen mit diesem Namensanfang entfernen */
	private function fremdWeg(Verbindung $db, string $anfang): void {
		foreach ($db->zeilen('SELECT table_name AS tabelle, constraint_name AS name FROM information_schema.referential_constraints
			WHERE constraint_schema = DATABASE()') as $z) {
			if (str_starts_with(Feld::text($z, 'tabelle'), $anfang)) {
				$db->ausfuehren('ALTER TABLE ' . $db->maskiert(Feld::text($z, 'tabelle')) . ' DROP FOREIGN KEY ' . $db->maskiert(Feld::text($z, 'name')));
			}
		}
	}

	/** @param array<string, list<Fremdschluessel>> $je */
	private function fremdDazu(Verbindung $db, array $je): void {
		$da = array_column($db->zeilen('SELECT constraint_name AS name FROM information_schema.referential_constraints
			WHERE constraint_schema = DATABASE()'), 'name');
		$db->ausfuehren('SET SESSION foreign_key_checks = 0');
		$bau = SchemaBau::fuer($db, true);
		$p = $this->fabrik->praefix();
		foreach ($je as $t => $liste) {
			foreach ($liste as $f) {
				if (!in_array($f->name, $da, true)) {
					$db->ausfuehren($bau->fremdschluessel($f, $db->maskiert($p . $t), $db->maskiert($p . $f->ziel)), [], $t);
				}
			}
		}
	}

	#[\Override]
	public function zurueck(array $fremdAlt): void {
		$db = $this->fabrik->neu();
		$db->sitzung(false);
		$da = $this->vorhanden($db);
		$umgeschaltet = false;
		foreach ($this->alt as $t) {
			$umgeschaltet = $umgeschaltet || isset($da[$this->altName($t)]);
		}
		if ($umgeschaltet) {
			$paare = [];
			foreach ($this->neu as $t) {
				if (isset($da[$this->fabrik->praefix() . $t]) && !isset($da[$this->neuName($t)])) {
					$paare[] = [$this->fabrik->praefix() . $t, $this->neuName($t)];
				}
			}
			foreach ($this->alt as $i => $t) {
				if (isset($da[$this->altName($t)])) {
					// Erst nach dem Umschalten entstanden, etwa durch „occ upgrade“: stünde der alten im Weg
					if (isset($da[$this->fabrik->praefix() . $t]) && !in_array($t, $this->neu, true)) {
						$paare[] = [$this->fabrik->praefix() . $t, 'ksn_' . $this->lauf . '_x' . (string)$i];
					}
					$paare[] = [$this->altName($t), $this->fabrik->praefix() . $t];
				}
			}
			$this->umbenennen($db, $paare);
		}
		$this->loeschen($db, 'ksn_' . $this->lauf . '_');
		$this->fremdDazu($db, $fremdAlt);
		$db->schliessen();
	}

	private function loeschen(Verbindung $db, string $anfang): void {
		$db->ausfuehren('SET SESSION foreign_key_checks = 0');
		foreach (array_keys($this->vorhanden($db)) as $name) {
			if (str_starts_with($name, $anfang)) {
				$db->ausfuehren('DROP TABLE ' . $db->maskiert($name));
			}
		}
	}

	#[\Override]
	public function kopieLoeschen(): void {
		$db = $this->fabrik->neu();
		$this->loeschen($db, 'ksa_' . $this->lauf . '_');
		$db->schliessen();
	}
}
