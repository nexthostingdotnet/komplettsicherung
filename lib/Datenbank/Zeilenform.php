<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Übersetzt eine Tabellenzeile in eine JSON-Zeile und zurück und berechnet ihren Prüfwert.
 *
 * JSON-Zeile: Liste der Werte in Spaltenreihenfolge. Binärspalten base64. Ausnahmen stehen als Objekt: {"b": base64} für
 * Bytes in einer Textspalte, {"t": text} für Text in einer Binärspalte (SQLite unterscheidet beides je Wert).
 * Der Prüfwert hängt nur vom Inhalt ab, nicht von der Schreibweise der Datenbankart (1.50 und 1.5, true und 1).
 */
final class Zeilenform {
	private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

	/** @var list<Spalte::*> */
	private array $arten;
	/** @var array<int, true> CHAR(n): Leerzeichen am Ende sind Füllung, PostgreSQL gibt sie aus, MySQL nicht */
	private array $gefuellt = [];

	public function __construct(Tabelle $t) {
		$this->arten = array_map(static fn (Spalte $s): string => $s->art, $t->spalten);
		foreach ($t->spalten as $i => $s) {
			if ($s->festeLaenge && $s->art === Spalte::TEXT) {
				$this->gefuellt[$i] = true;
			}
		}
	}

	/**
	 * @param list<mixed> $roh Werte aus der Datenbank
	 * @param array<int, bool> $alsText Binärspalten, deren Wert als Text abgelegt ist (SQLite)
	 * @param array<int, bool> $alsBytes Textspalten, deren Wert als Bytes abgelegt ist (SQLite)
	 * @return array{string, string} JSON-Zeile ohne Zeilenende, Prüfwert (roh)
	 */
	public function schreiben(array $roh, array $alsText = [], array $alsBytes = []): array {
		$aus = [];
		$gleit = false;
		$summe = '';
		foreach ($this->arten as $i => $art) {
			$w = self::einfach($roh[$i] ?? null);
			$summe .= self::teil($w, $art, isset($this->gefuellt[$i]));
			if (is_string($w)) {
				if ($art === Spalte::BINAER) {
					$aus[] = isset($alsText[$i]) && preg_match('//u', $w) === 1 ? ['t' => $w] : base64_encode($w);
				} else {
					$aus[] = isset($alsBytes[$i]) || preg_match('//u', $w) !== 1 ? ['b' => base64_encode($w)] : $w;
				}
			} elseif (is_float($w) && !is_finite($w)) {
				$aus[] = Dezimalzahl::kurz($w);
			} else {
				$gleit = $gleit || is_float($w);
				$aus[] = $w;
			}
		}
		return [$gleit ? '[' . implode(',', array_map(self::json(...), $aus)) . ']' : json_encode($aus, self::JSON), hash('sha256', $summe, true)];
	}

	/** Ein Wert der JSON-Zeile; eine Gleitkommazahl behält ihren Punkt, damit sie beim Lesen eine bleibt */
	private static function json(mixed $w): string {
		if (!is_float($w)) {
			return json_encode($w, self::JSON);
		}
		$w = Dezimalzahl::kurz($w);
		return str_contains($w, '.') ? $w : $w . '.0';
	}

	/**
	 * @return array{list<int|float|string|null>, array<int, bool>} Werte; Stellen, die als Bytes zu binden sind
	 */
	public function lesen(string $zeile): array {
		/** @var mixed $a */
		$a = json_decode($zeile, true, 4);
		if (!is_array($a) || !array_is_list($a) || count($a) !== count($this->arten)) {
			throw new DatenbankFehler(DatenbankFehler::INHALT, 'zeile');
		}
		$werte = [];
		$bytes = [];
		/** @var mixed $w */
		foreach ($a as $i => $w) {
			if (is_array($w)) {
				$t = Feld::textOderNull($w, 't');
				if ($t !== null) {
					$werte[] = $t;
					continue;
				}
				$w = Feld::text($w, 'b');
				$bytes[$i] = true;
			} elseif ($this->arten[$i] === Spalte::BINAER && is_string($w)) {
				$bytes[$i] = true;
			}
			if (isset($bytes[$i])) {
				$w = base64_decode((string)$w, true);
				if ($w === false) {
					throw new DatenbankFehler(DatenbankFehler::INHALT, 'zeile');
				}
			}
			if (is_bool($w)) {
				$w = (int)$w;
			}
			if ($w !== null && !is_int($w) && !is_float($w) && !is_string($w)) {
				throw new DatenbankFehler(DatenbankFehler::INHALT, 'zeile');
			}
			$werte[] = $w;
		}
		return [$werte, $bytes];
	}

	/** @param list<int|float|string|null> $werte */
	public function pruefwert(array $werte): string {
		$summe = '';
		foreach ($this->arten as $i => $art) {
			$summe .= self::teil($werte[$i] ?? null, $art, isset($this->gefuellt[$i]));
		}
		return hash('sha256', $summe, true);
	}

	/** Was PDO liefert, auf einfache Werte bringen: PostgreSQL gibt bytea als Datenstrom, Wahrheitswerte als bool */
	private static function einfach(mixed $w): int|float|string|null {
		if (is_resource($w)) {
			return (string)stream_get_contents($w);
		}
		if (is_bool($w)) {
			return (int)$w;
		}
		return is_int($w) || is_float($w) || is_string($w) ? $w : null;
	}

	/** @param Spalte::* $art */
	private static function teil(int|float|string|null $w, string $art, bool $gefuellt): string {
		if ($w === null) {
			return 'n;';
		}
		if (is_float($w)) {
			$w = Dezimalzahl::kurz($w);
		}
		$w = (string)$w;
		switch ($art) {
			case Spalte::TEXT:
				$w = $gefuellt ? rtrim($w, ' ') : $w;
				break;
			case Spalte::DEZIMAL:
				$w = Dezimalzahl::rein($w) ?? $w;
				break;
			case Spalte::GLEIT:
				$w = is_numeric($w) ? Dezimalzahl::kurz((float)$w) : $w;
				$w = $w === '-0' ? '0' : $w;
				break;
			case Spalte::ZEITPUNKT:
			case Spalte::UHRZEIT:
				$w = preg_replace(['/(?:\+00(?::?00)?|Z)$/D', '/(\.\d*?)0+$/D', '/\.$/D'], ['', '$1', ''], $w) ?? $w;
				break;
			case Spalte::JSON:
				$w = self::jsonOrdnung($w);
				break;
		}
		return strlen($w) . ':' . $w . ';';
	}

	private static function jsonOrdnung(string $w): string {
		/** @var mixed $a */
		$a = json_decode($w, false, 200, JSON_BIGINT_AS_STRING);
		if (!is_array($a) && !is_object($a)) {
			return $w;
		}
		try {
			return self::geordnet($a);
		} catch (\JsonException) {
			return $w;
		}
	}

	/** Schlüssel sortiert; {} und [] bleiben verschieden */
	private static function geordnet(mixed $w): string {
		if (is_array($w)) {
			return '[' . implode(',', array_map(self::geordnet(...), $w)) . ']';
		}
		if (is_object($w)) {
			$a = get_object_vars($w);
			ksort($a, SORT_STRING);
			$aus = [];
			/** @var mixed $x */
			foreach ($a as $k => $x) {
				/** @psalm-suppress RedundantCast ein Schlüssel aus Ziffern ist hier ein int */
				$aus[] = self::geordnet((string)$k) . ':' . self::geordnet($x);
			}
			return '{' . implode(',', $aus) . '}';
		}
		return is_float($w) && is_finite($w) ? Dezimalzahl::kurz($w) : json_encode($w, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}
}
