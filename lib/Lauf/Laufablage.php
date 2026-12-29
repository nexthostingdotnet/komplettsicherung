<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Lauf;

use OCA\Komplettsicherung\Db\Zeile;
use OCP\IDBConnection;

/**
 * Tabelle ks_lauf: je Sicherung oder Rückholung eine Zeile. Höchstens eine ist offen.
 *
 * @psalm-type Lauf = array{id: int, aufgabe: string, ausloeser: string, zustand: string, begonnen: int, geaendert: int, beendet: ?int, naechster: int, versuche: int, abstuerze: int, abbruch: bool, fehler: ?string, stand_name: ?string, ergebnis: array<array-key, mixed>}
 */
class Laufablage {
	public const SICHERN = 'sichern';
	public const HOLEN = 'holen';

	public const FERTIG = 'fertig';
	public const FEHLER = 'fehler';
	public const ABGEBROCHEN = 'abgebrochen';
	private const ENDE = "('fertig', 'fehler', 'abgebrochen')";
	private const SPALTEN = 'id, aufgabe, ausloeser, zustand, begonnen, geaendert, beendet, naechster, versuche, abstuerze, abbruch, fehler, stand_name, ergebnis';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function anlegen(string $aufgabe, string $ausloeser, string $zustand, int $jetzt, array $daten): int {
		$this->db->executeStatement('INSERT INTO *PREFIX*ks_lauf (aufgabe, ausloeser, zustand, begonnen, geaendert, daten) VALUES (?, ?, ?, ?, ?, ?)',
			[$aufgabe, $ausloeser, $zustand, $jetzt, $jetzt, self::packen($daten)]);
		return $this->offen()['id'] ?? 0;
	}

	/** @return Lauf|null */
	public function offen(): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT ' . self::SPALTEN . ' FROM *PREFIX*ks_lauf WHERE zustand NOT IN ' . self::ENDE . ' ORDER BY id DESC LIMIT 1'));
		return $z === null ? null : self::aus($z);
	}

	/** @return Lauf|null */
	public function lesen(int $id): ?array {
		$z = Zeile::eine($this->db->executeQuery('SELECT ' . self::SPALTEN . ' FROM *PREFIX*ks_lauf WHERE id = ' . $id));
		return $z === null ? null : self::aus($z);
	}

	/**
	 * Neueste zuerst.
	 *
	 * @return list<Lauf>
	 */
	public function letzte(int $zahl, ?string $aufgabe = null): array {
		$r = $aufgabe === null
			? $this->db->executeQuery('SELECT ' . self::SPALTEN . ' FROM *PREFIX*ks_lauf ORDER BY id DESC LIMIT ' . $zahl)
			: $this->db->executeQuery('SELECT ' . self::SPALTEN . ' FROM *PREFIX*ks_lauf WHERE aufgabe = ? ORDER BY id DESC LIMIT ' . $zahl, [$aufgabe]);
		return array_map(self::aus(...), Zeile::alle($r));
	}

	/** Beginn des letzten Laufs mit diesem Auslöser, 0 = nie */
	public function letzterBeginn(string $ausloeser): int {
		return Zeile::int(Zeile::eine($this->db->executeQuery('SELECT MAX(begonnen) AS b FROM *PREFIX*ks_lauf WHERE ausloeser = ?', [$ausloeser])) ?? [], 'b');
	}

	/** @return array<array-key, mixed> Zwischenstand */
	public function daten(int $id): array {
		return self::auspacken(Zeile::str(Zeile::eine($this->db->executeQuery('SELECT daten FROM *PREFIX*ks_lauf WHERE id = ' . $id)) ?? [], 'daten'));
	}

	/** Zwischenstand sichern. Ein gesicherter Fortschritt setzt den Zähler harter Abbrüche zurück. */
	public function sichern(int $id, string $zustand, array $daten, int $jetzt): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET zustand = ?, daten = ?, geaendert = ?, abstuerze = 0 WHERE id = ?', [$zustand, self::packen($daten), $jetzt, $id]);
	}

	/** Vor dem Weiterarbeiten hochzählen; bleibt der Prozess hart stehen, bleibt der Zähler oben. */
	public function begonnen(int $id): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET abstuerze = abstuerze + 1 WHERE id = ' . $id);
	}

	/** Sauber angehalten (Zeit um oder Fehler mit neuem Versuch) */
	public function angehalten(int $id): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET abstuerze = 0 WHERE id = ' . $id);
	}

	/** Vorübergehender Fehler: später noch einmal */
	public function spaeter(int $id, string $fehler, int $versuche, int $naechster): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET fehler = ?, versuche = ?, naechster = ?, abstuerze = 0 WHERE id = ?', [$fehler, $versuche, $naechster, $id]);
	}

	public function fehlerVorbei(int $id): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET fehler = NULL, versuche = 0, naechster = 0 WHERE id = ' . $id);
	}

	public function standNennen(int $id, string $stand): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET stand_name = ? WHERE id = ?', [$stand, $id]);
	}

	public function beenden(int $id, string $zustand, ?string $fehler, array $ergebnis, int $jetzt): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET zustand = ?, fehler = ?, ergebnis = ?, beendet = ?, geaendert = ?, daten = NULL WHERE id = ?',
			[$zustand, $fehler, json_encode($ergebnis, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $jetzt, $jetzt, $id]);
	}

	public function abbruchWuenschen(int $id): void {
		$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET abbruch = 1 WHERE id = ' . $id);
	}

	public function abbruchGewuenscht(int $id): bool {
		return Zeile::int(Zeile::eine($this->db->executeQuery('SELECT abbruch FROM *PREFIX*ks_lauf WHERE id = ' . $id)) ?? [], 'abbruch') === 1;
	}

	/** @return list<string> Stände, die diese Nextcloud geschrieben und nicht selbst gelöscht hat, auch von Läufen, die danach nicht zu Ende kamen */
	public function bekannteStaende(): array {
		return array_map(static fn (array $z): string => Zeile::str($z, 'stand_name'),
			Zeile::alle($this->db->executeQuery('SELECT stand_name FROM *PREFIX*ks_lauf WHERE stand_name IS NOT NULL AND stand_weg = 0')));
	}

	/** @return \Generator<int, array{stand: string, begonnen: int, beendet: ?int, ergebnis: array<array-key, mixed>}> dieselben wie bekannteStaende(true), neueste zuerst */
	public function gesicherte(): \Generator {
		$r = $this->db->executeQuery('SELECT stand_name, begonnen, beendet, ergebnis FROM *PREFIX*ks_lauf WHERE stand_name IS NOT NULL AND stand_weg = 0 ORDER BY id DESC');
		foreach (Zeile::alle($r) as $z) {
			yield ['stand' => Zeile::str($z, 'stand_name'), 'begonnen' => Zeile::int($z, 'begonnen'), 'beendet' => Zeile::intOderNull($z, 'beendet'), 'ergebnis' => Zeile::ausJson(Zeile::str($z, 'ergebnis'), 10)];
		}
	}

	/**
	 * @param list<string> $staende
	 * @return list<string> davon alle, die nicht von dieser Nextcloud stammen
	 */
	public function fremdeStaende(array $staende): array {
		$eigene = array_map(static fn (array $z): string => Zeile::str($z, 'stand_name'),
			Zeile::alle($this->db->executeQuery('SELECT stand_name FROM *PREFIX*ks_lauf WHERE stand_name IS NOT NULL')));
		return array_values(array_diff($staende, $eigene));
	}

	/** @param list<string> $staende */
	public function standWeg(array $staende): void {
		foreach ($staende as $s) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET stand_weg = 1 WHERE stand_name = ?', [$s]);
		}
	}

	/**
	 * Diese liegen am Ziel. War einer schon abgeschrieben, wird er ab jetzt wieder erwartet.
	 *
	 * @param list<string> $staende
	 */
	public function standDa(array $staende): void {
		$weg = array_map(static fn (array $z): string => Zeile::str($z, 'stand_name'),
			Zeile::alle($this->db->executeQuery('SELECT stand_name FROM *PREFIX*ks_lauf WHERE stand_name IS NOT NULL AND stand_weg = 1')));
		foreach (array_intersect($weg, $staende) as $s) {
			$this->db->executeStatement('UPDATE *PREFIX*ks_lauf SET stand_weg = 0 WHERE stand_name = ?', [$s]);
		}
	}

	/** Alte Zeilen ohne Stand am Ziel nach einem Jahr entfernen */
	public function ausduennen(int $vor): void {
		$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf WHERE begonnen < ' . $vor . ' AND zustand IN ' . self::ENDE . ' AND (stand_name IS NULL OR stand_weg = 1)');
	}

	public function leeren(): void {
		$this->db->executeStatement('DELETE FROM *PREFIX*ks_lauf');
	}

	private static function packen(array $daten): string {
		return base64_encode((string)gzcompress(json_encode($daten, JSON_THROW_ON_ERROR), 1));
	}

	/** @return array<array-key, mixed> */
	private static function auspacken(string $text): array {
		$roh = $text === '' ? false : @gzuncompress((string)base64_decode($text, true));
		return $roh === false ? [] : Zeile::ausJson($roh);
	}

	/**
	 * @param array<string, mixed> $z
	 * @return Lauf
	 */
	private static function aus(array $z): array {
		return ['id' => Zeile::int($z, 'id'), 'aufgabe' => Zeile::str($z, 'aufgabe'), 'ausloeser' => Zeile::str($z, 'ausloeser'), 'zustand' => Zeile::str($z, 'zustand'),
			'begonnen' => Zeile::int($z, 'begonnen'), 'geaendert' => Zeile::int($z, 'geaendert'), 'beendet' => Zeile::intOderNull($z, 'beendet'),
			'naechster' => Zeile::int($z, 'naechster'), 'versuche' => Zeile::int($z, 'versuche'), 'abstuerze' => Zeile::int($z, 'abstuerze'),
			'abbruch' => Zeile::int($z, 'abbruch') === 1, 'fehler' => Zeile::strOderNull($z, 'fehler'), 'stand_name' => Zeile::strOderNull($z, 'stand_name'),
			'ergebnis' => Zeile::json($z, 'ergebnis')];
	}
}
