<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Datenbank;

/**
 * Bringt die Werte einer Zeile in die Form, in der eine andere Datenbankart sie ablegt und wieder ausgibt.
 *
 * Was die Zielspalte nicht genau fassen kann, bekommt den nächstliegenden Wert, den sie fasst, und wird je Spalte gezählt:
 * Ein einzelner Wert hält so nicht die ganze Rückholung auf, und niemand hält ihn für unverändert. Der Prüfwert der neuen
 * Tabelle entsteht aus genau den Werten von hier; schreibt die Datenbank etwas anderes, fällt es weiter auf.
 */
final class Umsetzung {
	private const FALSCH = [0, '0', 'f', 'false', ''];
	private const RICHTIG = [1, '1', 't', 'true'];
	private const INT_MAX = '9223372036854775807';
	/** MariaDB nimmt höchstens so tief verschachteltes JSON */
	private const JSON_TIEFE = 32;
	private const INT_MIN = '-9223372036854775808';

	/** @var array<string, int> */
	private array $angepasst = [];
	private bool $genau = true;

	/**
	 * @param Tabelle $quelle Spalten der Sicherung
	 * @param Tabelle $ziel dieselben Spalten in derselben Reihenfolge, wie sie im Ziel angelegt sind
	 * @param Verbindung::* $art Datenbankart des Ziels
	 * @param Verbindung::* $von Datenbankart der Sicherung
	 */
	public function __construct(
		private Tabelle $quelle,
		private Tabelle $ziel,
		private string $art,
		private string $von,
	) {
	}

	/** @return array<string, int> Spalte => Werte, die nicht genau zu übernehmen waren */
	public function angepasst(): array {
		return $this->angepasst;
	}

	/**
	 * @param list<int|float|string|null> $werte
	 * @param array<int, bool> $alsBytes Stellen, die als Bytes in der Sicherung stehen
	 * @return array{list<int|float|string|null>, array<int, bool>} dasselbe für das Ziel
	 */
	public function zeile(array $werte, array $alsBytes): array {
		$aus = [];
		$bytes = [];
		foreach ($werte as $i => $w) {
			$s = $this->ziel->spalten[$i];
			if ($w === null) {
				$aus[] = null;
				continue;
			}
			$this->genau = true;
			$aus[] = $this->wert($w, $this->quelle->spalten[$i], $s);
			if (!$this->warGenau()) {
				$this->angepasst[$s->name] = ($this->angepasst[$s->name] ?? 0) + 1;
			}
			// PostgreSQL nimmt Bytes nur für bytea; SQLite behält ungültiges UTF-8 als Bytes
			if ($s->art === Spalte::BINAER || $this->art === Verbindung::SQLITE && isset($alsBytes[$i])) {
				$bytes[$i] = true;
			}
		}
		return [$aus, $bytes];
	}

	private function wert(int|float|string $w, Spalte $q, Spalte $s): int|float|string|null {
		return match ($s->art) {
			Spalte::GANZ => $this->ganz($w, $s, $this->grenzen($s)),
			Spalte::WAHR => $this->wahr($w, $s),
			Spalte::DEZIMAL => $this->dezimal($w, $s),
			Spalte::GLEIT => $this->gleit($w, $q, $s),
			Spalte::TEXT => $this->text(self::alsText($w), $q, $s),
			Spalte::BINAER => $this->binaer(self::alsText($w), $s),
			Spalte::ZEITPUNKT, Spalte::DATUM => $this->zeitpunkt(self::alsText($w), $s),
			Spalte::UHRZEIT => $this->uhrzeit(self::alsText($w), $s),
			Spalte::JSON => $this->json(self::alsText($w)),
			Spalte::FREMD => $w,
		};
	}

	private function warGenau(): bool {
		return $this->genau;
	}

	private static function alsText(int|float|string $w): string {
		return is_float($w) ? Dezimalzahl::kurz($w) : (string)$w;
	}

	/** Nichts Passendes: leer, und wo das nicht geht, der neutrale Wert der Spaltenart */
	private function ersatz(Spalte $s): ?string {
		$this->genau = false;
		return $s->nullErlaubt ? null : match ($s->art) {
			Spalte::ZEITPUNKT => '1970-01-01 00:00:00',
			Spalte::DATUM => '1970-01-01',
			Spalte::UHRZEIT => '00:00:00',
			default => '0',
		};
	}

	/**
	 * Kleinster und größter Wert; dieselben Typen wie in SchemaBau::uebersetzt()
	 *
	 * @return array{string, string}
	 */
	private function grenzen(Spalte $s): array {
		if ($this->art === Verbindung::SQLITE) {
			return [self::INT_MIN, self::INT_MAX];
		}
		if ($s->ohneVorzeichen && $this->art === Verbindung::MYSQL) {
			return ['0', $s->groesse <= 16 ? '65535' : ($s->groesse <= 32 ? '4294967295' : '18446744073709551615')];
		}
		$bits = $s->ohneVorzeichen ? 2 * $s->groesse : $s->groesse;
		return match (true) {
			$bits <= 16 => ['-32768', '32767'],
			$bits <= 32 => ['-2147483648', '2147483647'],
			default => [self::INT_MIN, self::INT_MAX],
		};
	}

	/** @param array{string, string} $grenzen */
	private function ganz(int|float|string $w, Spalte $s, array $grenzen): int|string|null {
		$rein = Dezimalzahl::rein(self::alsText($w));
		if ($rein === null) {
			return in_array($w, self::RICHTIG, true) ? 1 : (in_array($w, ['f', 'false'], true) ? 0 : $this->ersatz($s));
		}
		$z = str_contains($rein, '.') ? Dezimalzahl::passend($rein, strlen($rein), 0) : $rein;
		$z = Dezimalzahl::kleiner($z, $grenzen[0]) ? $grenzen[0] : (Dezimalzahl::kleiner($grenzen[1], $z) ? $grenzen[1] : $z);
		$this->genau = $z === $rein;
		return self::int($z) ?? $z;
	}

	/** @return int|null null = zu groß für 64 Bit mit Vorzeichen */
	private static function int(string $rein): ?int {
		return Dezimalzahl::kleiner($rein, self::INT_MIN) || Dezimalzahl::kleiner(self::INT_MAX, $rein) ? null : (int)$rein;
	}

	private function wahr(int|float|string $w, Spalte $s): int|string|null {
		// Leerer Text (SQLite) ist weder wahr noch falsch
		$this->genau = $w !== '';
		if (in_array($w, self::FALSCH, true) || in_array($w, self::RICHTIG, true)) {
			return in_array($w, self::RICHTIG, true) ? 1 : 0;
		}
		if ($this->art !== Verbindung::PGSQL) {
			return $this->ganz($w, $s, $this->art === Verbindung::MYSQL ? ['-128', '127'] : [self::INT_MIN, self::INT_MAX]);
		}
		// PostgreSQL kennt nur wahr und falsch: 2 oder -1 wird wahr
		$this->genau = false;
		return Dezimalzahl::rein(self::alsText($w)) === '0' ? 0 : 1;
	}

	private function dezimal(int|float|string $w, Spalte $s): int|float|string|null {
		$text = self::alsText($w);
		if ($this->art === Verbindung::SQLITE && in_array($text, ['Infinity', '-Infinity'], true)) {
			return $text === 'Infinity' ? INF : -INF;
		}
		$rein = Dezimalzahl::rein($text);
		if ($rein === null) {
			return $this->ersatz($s);
		}
		if ($this->art === Verbindung::SQLITE) {
			// SQLite kennt nur ganze Zahlen mit 64 Bit und Gleitkommazahlen
			$ganz = str_contains($rein, '.') ? null : self::int($rein);
			if ($ganz !== null) {
				return $ganz;
			}
			$f = (float)$rein;
			$this->genau = Dezimalzahl::ausGleit($f) === $rein;
			return $f;
		}
		$stellen = $s->stellen;
		if ($this->art === Verbindung::MYSQL) {
			$stellen = [min(65, $stellen[0] ?? 65), min(30, max(0, $stellen[1] ?? 30))];
		}
		if ($stellen === null) {
			return $rein;
		}
		$passend = Dezimalzahl::passend($rein, $stellen[0], max(0, $stellen[1]));
		$this->genau = $passend === $rein;
		return $passend;
	}

	private function gleit(int|float|string $w, Spalte $q, Spalte $s): int|float|string|null {
		$text = self::alsText($w);
		if ($text === 'NaN') {
			return $this->art === Verbindung::PGSQL ? $text : $this->ersatz($s);
		}
		if ($text === 'Infinity' || $text === '-Infinity') {
			$this->genau = $this->art !== Verbindung::MYSQL;
			$f = $this->genau ? INF : PHP_FLOAT_MAX;
			return $text === 'Infinity' ? $f : -$f;
		}
		$rein = Dezimalzahl::rein($text);
		if ($rein === null) {
			return $this->ersatz($s);
		}
		$f = (float)$text;
		$this->genau = $q->art === Spalte::GLEIT || Dezimalzahl::ausGleit($f) === $rein;
		return $f;
	}

	private function text(string $w, Spalte $q, Spalte $s): string {
		if ($q->festeLaenge && $q->art === Spalte::TEXT && $this->von === Verbindung::PGSQL) {
			// PostgreSQL füllt CHAR(n) beim Ausgeben auf; diese Leerzeichen gehören nicht zum Wert
			$w = rtrim($w, ' ');
		}
		if ($this->art === Verbindung::SQLITE) {
			return $w;
		}
		$neu = preg_match('//u', $w) === 1 ? $w : mb_scrub($w, 'UTF-8');
		if ($this->art === Verbindung::PGSQL) {
			$neu = str_replace("\0", '', $neu);
		}
		if (!$s->breit() && strlen($neu) > $s->groesse && mb_strlen($neu, 'UTF-8') > $s->groesse) {
			$neu = mb_substr($neu, 0, $s->groesse, 'UTF-8');
		}
		if ($s->festeLaenge) {
			// SQLite behält Leerzeichen am Ende, CHAR(n) nirgends sonst
			$neu = rtrim($neu, ' ');
		}
		$this->genau = $neu === $w;
		return $neu;
	}

	private function binaer(string $w, Spalte $s): string {
		if ($this->art !== Verbindung::MYSQL || $s->breit()) {
			return $w;
		}
		$neu = substr($w, 0, $s->groesse);
		if ($s->festeLaenge) {
			$neu = str_pad($neu, $s->groesse, "\0");
		}
		$this->genau = $neu === $w;
		return $neu;
	}

	private function zeitpunkt(string $w, Spalte $s): ?string {
		$sqlite = $this->art === Verbindung::SQLITE;
		if (in_array($w, ['infinity', '-infinity'], true)) {
			return $this->art === Verbindung::MYSQL ? $this->rand($w === 'infinity', $s) : $w;
		}
		if (preg_match('/^(\d{4,6})-(\d\d)-(\d\d)(?:[ T](\d\d):(\d\d)(?::(\d\d)(?:\.(\d+))?)?\s?(Z|[+-](?:[01]\d|2[0-3])(?::?[0-5]\d){0,2})?)?( BC)?$/D', $w, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
			return $sqlite ? $w : $this->ersatz($s);
		}
		[$jahr, $monat, $tag] = [(string)$m[1], (string)$m[2], (string)$m[3]];
		[$h, $min, $sek, $bruch, $zone, $vorChristus] = array_slice($m, 4);
		$null = (int)$jahr === 0 && $monat === '00' && $tag === '00';
		$gut = checkdate((int)$monat, (int)$tag, max(1, (int)$jahr)) && (int)$h < 24 && (int)$min < 60 && (int)$sek < 60;
		if (!$gut && !$sqlite && !($null && $this->art === Verbindung::MYSQL)) {
			return $this->ersatz($s);
		}
		if ($this->art === Verbindung::MYSQL && ($vorChristus !== null || strlen($jahr) > 4)) {
			return $this->rand($vorChristus === null, $s);
		}
		$zeit = $jahr . '-' . $monat . '-' . $tag . ' ' . ($h ?? '00') . ':' . ($min ?? '00') . ':' . ($sek ?? '00');
		if ($gut && $zone !== null && preg_match('/^(?:Z|[+-]00(?::?00){0,2})$/D', $zone) !== 1 && strlen($jahr) === 4) {
			// Mit Zeitzone abgelegt: überall sonst steht hier UTC
			$zeit = (new \DateTimeImmutable($zeit . substr($zone, 0, 3) . ':' . (substr(str_replace(':', '', $zone), 3, 2) ?: '00')))
				->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		}
		// PostgreSQL kennt kein Jahr 0 und endet bei 294276; auch die Umrechnung nach UTC kann über den Rand führen
		$j = (int)$zeit;
		if (!$sqlite && $vorChristus === null && ($this->art === Verbindung::PGSQL ? $j < 1 || $j > 294276 : $j < 0 || $j > 9999)) {
			return $this->rand($j > 0, $s);
		}
		$ende = $vorChristus ?? '';
		if ($s->art === Spalte::DATUM) {
			$this->genau = str_ends_with($zeit, ' 00:00:00') && rtrim($bruch ?? '', '0') === '';
			return substr($zeit, 0, -9) . $ende;
		}
		return $zeit . $this->bruch($bruch ?? '', $s) . $ende;
	}

	/** Was außerhalb liegt: der erste oder letzte Tag, den jede Datenbank kennt */
	private function rand(bool $oben, Spalte $s): string {
		$this->genau = false;
		return $s->art === Spalte::DATUM ? ($oben ? '9999-12-31' : '0001-01-01') : ($oben ? '9999-12-31 23:59:59' : '0001-01-01 00:00:00');
	}

	/** Bruchteile der Sekunde, abgeschnitten auf die Stellen der Spalte */
	private function bruch(string $bruch, Spalte $s): string {
		$bruch = rtrim($bruch, '0');
		$neu = $this->art === Verbindung::SQLITE ? $bruch : rtrim(substr($bruch, 0, $s->bruchstellen()), '0');
		$this->genau = $this->genau && $neu === $bruch;
		return $neu === '' ? '' : '.' . $neu;
	}

	private function uhrzeit(string $w, Spalte $s): ?string {
		if (preg_match('/^(-?)(\d{1,3}):(\d\d)(?::(\d\d)(?:\.(\d+))?)?(?:Z|\+00(?::?00)?)?$/D', $w, $m, PREG_UNMATCHED_AS_NULL) !== 1 || (int)$m[3] > 59 || (int)$m[4] > 59) {
			return $this->art === Verbindung::SQLITE ? $w : $this->ersatz($s);
		}
		$h = (int)$m[2];
		if ($this->art === Verbindung::PGSQL && ($h > 23 || $m[1] === '-') || $this->art === Verbindung::MYSQL && $h > 838) {
			// MySQL zählt damit auch Dauern bis 838 Stunden, PostgreSQL nur Uhrzeiten
			$this->genau = false;
			return $this->art === Verbindung::PGSQL ? ($m[1] === '-' ? '00:00:00' : '23:59:59') : (string)$m[1] . '838:59:59';
		}
		return (string)$m[1] . sprintf('%02d', $h) . ':' . (string)$m[3] . ':' . ($m[4] ?? '00') . $this->bruch($m[5] ?? '', $s);
	}

	private function json(string $w): string {
		if ($this->art === Verbindung::SQLITE) {
			return $w;
		}
		$gut = json_decode($w, true, $this->art === Verbindung::MYSQL ? self::JSON_TIEFE : 512) !== null || json_last_error() === JSON_ERROR_NONE;
		// PHP nimmt auch „True“ und „NULL“, die Datenbanken nicht
		if ($gut && preg_match('/[A-DF-Z]/', preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $w) ?? '') !== 1) {
			return $w;
		}
		// Kein gültiges oder zu tief verschachteltes JSON: als Text darin aufheben, statt es zu verlieren
		$this->genau = false;
		return (string)json_encode($w, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
