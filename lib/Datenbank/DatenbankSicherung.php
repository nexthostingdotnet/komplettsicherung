<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCA\Komplettsicherung\Lauf\DatenbankQuelle;
use OCA\Komplettsicherung\Lauf\Zeitbudget;

/**
 * Sichert alle Tabellen dieser Nextcloud als Blöcke, ohne mysqldump oder pg_dump.
 *
 * Reicht das Zeitbudget, läuft alles in einem Prozess in einer einzigen Lesetransaktion: Der Dump zeigt genau einen
 * Zeitpunkt, `genau` ist wahr. Ist das Budget vorher verbraucht, geht es beim nächsten Aufruf mit einer neuen
 * Transaktion hinter der letzten Zeile weiter, und `genau` ist falsch.
 *
 * Ergebnis: ['format' => 1, 'db_art', 'db_version', 'schema' => list<Block-ID>, 'tabellen' => list<['name' (ohne Präfix),
 * 'zeilen', 'pruefsumme', 'bytes', 'bloecke' => list<Block-ID>, 'ohne_inhalt'?: true]>, 'hinweise' => list<['art', 'tabelle']>]
 *
 * @psalm-api
 */
class DatenbankSicherung implements DatenbankQuelle {
	public const FORMAT = 1;
	/** Tabellen, deren Aufbau mitkommt, deren Inhalt aber nur für den laufenden Server gilt */
	private const OHNE_INHALT = '/^(ks_block|ks_lauf\w*|file_locks|bruteforce_attempts)$/D';
	private const NEUSTARTS = 5;

	public function __construct(
		private VerbindungFabrik $fabrik,
	) {
	}

	/**
	 * @param array<array-key, mixed> $stand leer beim ersten Aufruf, danach die letzte Rückgabe; passt in JSON
	 * @return array{fertig: bool, stand: array<string, mixed>, ergebnis: ?array<string, mixed>, genau: bool}
	 * @throws DatenbankFehler
	 */
	#[\Override]
	public function schritt(BlockSenke $senke, array $stand, Zeitbudget $budget): array {
		$db = $this->fabrik->neu();
		$abbild = '';
		try {
			$db->sitzung(false);
			if ($db->art === Verbindung::SQLITE && strtolower($db->wert('PRAGMA journal_mode') ?? '') !== 'wal') {
				// Ohne WAL sperrt ein lesender Dump jeden Schreiber aus, auch den eigenen Lauf. Dann aus einer Kopie lesen.
				$abbild = $this->abbild($db);
				$db->schliessen();
				$db = Verbindung::sqliteDatei($abbild, $db->praefix);
			}
			self::momentaufnahme($db);
			return $this->lesen($db, $senke, $stand, $budget);
		} finally {
			$db->verwerfen();
			$db->schliessen();
			if ($abbild !== '') {
				@unlink($abbild);
			}
		}
	}

	private static function momentaufnahme(Verbindung $db): void {
		if ($db->art === Verbindung::MYSQL) {
			$db->ausfuehren('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
			$db->ausfuehren('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
		} elseif ($db->art === Verbindung::PGSQL) {
			$db->ausfuehren('BEGIN');
			$db->ausfuehren('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
		} else {
			$db->ausfuehren('BEGIN');
		}
		// Der erste Lesezugriff legt den Zeitpunkt fest
		$db->wert($db->art === Verbindung::SQLITE ? 'SELECT count(*) FROM sqlite_master' : 'SELECT 1');
	}

	private function abbild(Verbindung $db): string {
		$ordner = dirname($this->fabrik->datei());
		$reste = glob($ordner . '/komplettsicherung-abbild-*.db');
		foreach ($reste === false ? [] : $reste as $rest) {
			@unlink($rest);
		}
		$datei = $ordner . '/komplettsicherung-abbild-' . bin2hex(random_bytes(6)) . '.db';
		$db->ausfuehren('VACUUM INTO ?', [$datei], 'abbild');
		return $datei;
	}

	/**
	 * @param array<array-key, mixed> $stand
	 * @return array{fertig: bool, stand: array<string, mixed>, ergebnis: ?array<string, mixed>, genau: bool}
	 */
	private function lesen(Verbindung $db, BlockSenke $senke, array $stand, Zeitbudget $budget): array {
		$leser = SchemaLeser::fuer($db);
		$tabellen = $leser->lesen();
		$aufbau = self::aufbau($tabellen);
		$neustarts = Feld::zahlOderNull($stand, 'neustarts') ?? 0;
		if ($stand !== [] && Feld::textOderNull($stand, 'aufbau') !== $aufbau) {
			// Eine App hat zwischen zwei Teilen Tabellen umgebaut: von vorn, sonst passen Aufbau und Zeilen nicht zusammen
			if (++$neustarts > self::NEUSTARTS) {
				throw new DatenbankFehler(DatenbankFehler::SCHEMA_WECHSELT);
			}
			$stand = [];
		}
		if ($stand === []) {
			$schema = new BlockSchreiber($senke, 's');
			foreach ($tabellen as $t) {
				$json = json_encode($t->alsArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
				$schema->zeile($json, hash('sha256', $json, true));
			}
			$stand = ['aufbau' => $aufbau, 'neustarts' => $neustarts, 'schema' => $schema->abschliessen(), 'tabellen' => [], 'offen' => null,
				'hinweise' => $leser->hinweise()];
		}
		$fertige = Feld::felder($stand, 'tabellen');
		/** @var mixed $offen */
		$offen = $stand['offen'] ?? null;
		$offen = is_array($offen) ? $offen : null;
		$fertig = true;
		// Auch wenn das Öffnen schon alle Zeit gebraucht hat: Jeder Teil kommt mindestens ein Stück voran
		$voran = false;
		foreach (array_slice($tabellen, count($fertige)) as $t) {
			if ($voran && $budget->abgelaufen()) {
				$fertig = false;
				break;
			}
			$teil = $this->tabelle($db, $senke, $t, $offen, $budget);
			$voran = true;
			$offen = $teil['nach'] === null ? null : $teil;
			if ($offen !== null) {
				$fertig = false;
				break;
			}
			unset($teil['nach']);
			$fertige[] = $teil;
		}
		$genau = $fertig && $neustarts === 0 && !isset($stand['geteilt']) && $leser->transaktional();
		$neu = ['aufbau' => $aufbau, 'neustarts' => $neustarts, 'schema' => $stand['schema'] ?? [], 'tabellen' => $fertige, 'offen' => $offen,
			'hinweise' => $stand['hinweise'] ?? []];
		if (!$fertig) {
			return ['fertig' => false, 'stand' => $neu + ['geteilt' => true], 'ergebnis' => null, 'genau' => false];
		}
		return ['fertig' => true, 'stand' => $neu, 'genau' => $genau, 'ergebnis' => [
			'format' => self::FORMAT,
			'db_art' => $db->art,
			'db_version' => $db->version(),
			'schema' => $neu['schema'],
			'tabellen' => $fertige,
			'hinweise' => $neu['hinweise'],
		]];
	}

	/**
	 * Eine Tabelle, ganz oder ab der gemerkten Zeile
	 *
	 * @param array<array-key, mixed>|null $offen
	 * @return array<string, mixed> mit 'nach' = null, wenn die Tabelle fertig ist
	 */
	private function tabelle(Verbindung $db, BlockSenke $senke, Tabelle $t, ?array $offen, Zeitbudget $budget): array {
		$kopf = ['name' => $t->name, 'zeilen' => 0, 'pruefsumme' => (new Zeilensumme())->hex(), 'bytes' => 0, 'bloecke' => []];
		if (preg_match(self::OHNE_INHALT, $t->name) === 1) {
			return $kopf + ['ohne_inhalt' => true, 'nach' => null];
		}
		$ort = $db->maskiert($db->praefix . $t->name);
		$bisher = [];
		$nach = null;
		if ($offen !== null) {
			$bisher = Feld::bloecke($offen, 'bloecke');
			$nach = Feld::feld($offen, 'nach');
			$kopf['zeilen'] = Feld::zahl($offen, 'zeilen');
			$kopf['bytes'] = Feld::zahl($offen, 'bytes');
		}
		$summe = new Zeilensumme($offen === null ? '' : Feld::text($offen, 'pruefsumme'));
		$form = new Zeilenform($t);
		$schreiber = new BlockSchreiber($senke, 't');
		$leser = new TabellenLeser($db, $t, $ort);
		$zeilen = $kopf['zeilen'];
		$abgebrochen = false;
		foreach ($leser->lesen($nach) as [$roh, $alsText, $alsBytes]) {
			[$json, $wert] = $form->schreiben($roh, $alsText, $alsBytes);
			$schreiber->zeile($json, $wert);
			$summe->dazu($wert);
			$zeilen++;
			if ($zeilen % 500 === 0 && $leser->fortsetzbar() && $budget->abgelaufen()) {
				$abgebrochen = true;
				break;
			}
		}
		if ($offen === null && !$abgebrochen) {
			$soll = (int)($db->wert('SELECT count(*) FROM ' . $ort, [], $t->name) ?? '0');
			if ($soll !== $zeilen) {
				throw new DatenbankFehler(DatenbankFehler::ZEILENZAHL, $t->name);
			}
		}
		return ['name' => $t->name, 'zeilen' => $zeilen, 'pruefsumme' => $summe->hex(), 'bytes' => $kopf['bytes'] + $schreiber->bytes(),
			'bloecke' => [...$bisher, ...$schreiber->abschliessen()], 'nach' => $abgebrochen ? $leser->letzter() : null];
	}

	/**
	 * Kennung des Aufbaus, ohne die Zählerstände, die sich ständig ändern
	 *
	 * @param list<Tabelle> $tabellen
	 */
	private static function aufbau(array $tabellen): string {
		$h = hash_init('sha256');
		foreach ($tabellen as $t) {
			hash_update($h, json_encode(['naechster' => 0] + $t->alsArray(), JSON_THROW_ON_ERROR) . "\n");
		}
		return hash_final($h);
	}
}
