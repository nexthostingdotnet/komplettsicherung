<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/** Eine Spalte im eigenen, neutralen Schema. Alles darin ist geprüft, bevor daraus SQL wird. */
final class Spalte {
	public const GANZ = 'ganz';
	public const WAHR = 'wahr';
	public const DEZIMAL = 'dezimal';
	public const GLEIT = 'gleit';
	public const TEXT = 'text';
	public const BINAER = 'binaer';
	public const ZEITPUNKT = 'zeitpunkt';
	public const DATUM = 'datum';
	public const UHRZEIT = 'uhrzeit';
	public const JSON = 'json';
	/** Typ, den nur dieselbe Datenbankart kennt; Werte als Text */
	public const FREMD = 'fremd';

	/**
	 * @param self::* $art
	 * @param string $typ Typ in der Schreibweise der Quelle
	 * @param int $groesse Ganzzahl: Bits; Text und Binär: Länge, 0 = unbegrenzt
	 * @param array{0: int, 1: int}|null $stellen Dezimal: Stellen gesamt und nach dem Komma
	 * @param array{text?: string, jetzt?: true, ausdruck?: string}|null $vorgabe
	 * @param array{ausdruck: string, gespeichert: bool}|null $erzeugt
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $art,
		public readonly string $typ,
		public readonly int $groesse = 0,
		public readonly ?array $stellen = null,
		public readonly bool $ohneVorzeichen = false,
		public readonly bool $festeLaenge = false,
		public readonly bool $nullErlaubt = true,
		public readonly ?array $vorgabe = null,
		public readonly bool $zaehlt = false,
		public readonly ?array $erzeugt = null,
		public readonly string $sortierung = '',
		public readonly string $kommentar = '',
		public readonly bool $zeitBeiAenderung = false,
	) {
		Name::pruefen($name);
	}

	/** @return self::* */
	private static function art(string $art): string {
		return match ($art) {
			self::GANZ, self::WAHR, self::DEZIMAL, self::GLEIT, self::TEXT, self::BINAER, self::ZEITPUNKT, self::DATUM, self::UHRZEIT,
			self::JSON, self::FREMD => $art,
			default => throw new DatenbankFehler(DatenbankFehler::INHALT, 'art'),
		};
	}

	/** Text oder Binär ohne feste Obergrenze: kann sehr groß werden */
	public function breit(): bool {
		return in_array($this->art, [self::JSON, self::FREMD], true)
			|| (in_array($this->art, [self::TEXT, self::BINAER], true) && ($this->groesse === 0 || $this->groesse > 4000));
	}

	/** Stellen für Bruchteile einer Sekunde, abgelesen am Typ der Quelle. PostgreSQL meint ohne Angabe sechs, alle anderen keine. */
	public function bruchstellen(): int {
		return match (true) {
			preg_match('/^(?:datetime|timestamp|time)\s*\((\d)\)/Di', $this->typ, $m) === 1 => min(6, (int)$m[1]),
			preg_match('/^time(?:stamp)? with(?:out)? time zone$/D', $this->typ) === 1 => 6,
			default => 0,
		};
	}

	/** Dieselbe Spalte, die auch leer sein darf */
	public function mitNull(): self {
		return $this->nullErlaubt ? $this : self::ausArray(['null' => true] + $this->alsArray());
	}

	/** @return array<string, mixed> */
	public function alsArray(): array {
		return array_filter([
			'name' => $this->name,
			'art' => $this->art,
			'typ' => $this->typ,
			'groesse' => $this->groesse,
			'stellen' => $this->stellen,
			'ohne_vorzeichen' => $this->ohneVorzeichen,
			'feste_laenge' => $this->festeLaenge,
			'null' => $this->nullErlaubt,
			'vorgabe' => $this->vorgabe,
			'zaehlt' => $this->zaehlt,
			'erzeugt' => $this->erzeugt,
			'sortierung' => $this->sortierung,
			'kommentar' => $this->kommentar,
			'zeit_bei_aenderung' => $this->zeitBeiAenderung,
		], static fn (mixed $w): bool => $w !== null && $w !== false && $w !== '' && $w !== 0);
	}

	/** @param array<array-key, mixed> $a */
	public static function ausArray(array $a): self {
		$art = self::art(Feld::text($a, 'art'));
		$stellen = null;
		if (isset($a['stellen'])) {
			$s = Feld::feld($a, 'stellen');
			$stellen = [Feld::zahl($s, '0'), Feld::zahl($s, '1')];
		}
		$vorgabe = null;
		if (isset($a['vorgabe'])) {
			$v = Feld::feld($a, 'vorgabe');
			$vorgabe = match (true) {
				isset($v['jetzt']) => ['jetzt' => true],
				isset($v['ausdruck']) => ['ausdruck' => Feld::text($v, 'ausdruck')],
				default => ['text' => Feld::text($v, 'text')],
			};
		}
		$erzeugt = null;
		if (isset($a['erzeugt'])) {
			$e = Feld::feld($a, 'erzeugt');
			$erzeugt = ['ausdruck' => Feld::text($e, 'ausdruck'), 'gespeichert' => Feld::wahr($e, 'gespeichert')];
		}
		return new self(
			Feld::text($a, 'name'), $art, Feld::textOderNull($a, 'typ') ?? '', max(0, Feld::zahlOderNull($a, 'groesse') ?? 0),
			$stellen, Feld::wahr($a, 'ohne_vorzeichen'), Feld::wahr($a, 'feste_laenge'), Feld::wahr($a, 'null'), $vorgabe,
			Feld::wahr($a, 'zaehlt'), $erzeugt, Feld::textOderNull($a, 'sortierung') ?? '',
			Feld::textOderNull($a, 'kommentar') ?? '', Feld::wahr($a, 'zeit_bei_aenderung'),
		);
	}
}
