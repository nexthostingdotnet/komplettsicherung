<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

/**
 * Liest eine config.php aus der Sicherung, ohne sie auszuführen. Verstanden wird nur `$CONFIG = array(…)` oder `[…]` aus
 * festen Werten, also alles, was Nextcloud selbst schreibt und fast alles, was von Hand darin steht. Werte, die Code sind
 * (getenv(), Konstanten, Verkettungen), werden ausgelassen und genannt.
 *
 * @psalm-type Wert = scalar|null|array<array-key, mixed>
 */
final class KonfigLeser {
	private const TIEFE = 12;
	private const BYTES = 4 * 1024 * 1024;

	/** @var list<array{string, string}> Art und Text: t Text, z Zahl, w Wort, s Zeichen */
	private array $teile = [];
	private int $i = 0;
	/** @var list<string> */
	private array $ausgelassen = [];

	/** @return list<string> Schlüssel, deren Wert kein fester Wert war */
	public function ausgelassen(): array {
		return $this->ausgelassen;
	}

	/**
	 * @return array<string, mixed>
	 * @throws GanzFehler
	 */
	public function lesen(string $php): array {
		if (strlen($php) > self::BYTES || preg_match('/^\xEF?\xBB?\xBF?\s*<\?php\b/', $php, $m) !== 1) {
			throw new GanzFehler(GanzFehler::KONFIG_INHALT);
		}
		$this->zerlegen(substr($php, strlen($m[0])));
		$this->i = 0;
		$this->ausgelassen = [];
		$aus = [];
		$gefunden = false;
		for ($n = count($this->teile); $this->i < $n; $this->i++) {
			if ($this->ist('w', '$CONFIG') && $this->ist('s', '=', 1)) {
				$this->i += 2;
				$gefunden = true;
				$aus = [];
				$liste = $this->liste('', 0) ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT);
				/** @var mixed $w */
				foreach ($liste as $k => $w) {
					/** @psalm-suppress MixedAssignment */
					$aus[(string)$k] = $w;
				}
			}
		}
		$this->teile = [];
		if (!$gefunden) {
			throw new GanzFehler(GanzFehler::KONFIG_INHALT);
		}
		return $aus;
	}

	private function zerlegen(string $php): void {
		$this->teile = [];
		$ab = 0;
		$laenge = strlen($php);
		$muster = '~\G(?:(?<leer>\s+|\#(?!\[)[^\n]*|//[^\n]*|/\*.*?\*/)'
			. '|(?<einfach>\'(?:[^\'\\\\]|\\\\.)*+\')|(?<doppelt>"(?:[^"\\\\]|\\\\.)*+")'
			. '|(?<zahl>0[xX][0-9a-fA-F]+|\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)'
			. '|(?<wort>\$?[A-Za-z_\\\\][A-Za-z0-9_\\\\]*)|(?<zeichen>=>|::|->|\?>|.))~As';
		while ($ab < $laenge) {
			if (preg_match($muster, $php, $m, PREG_UNMATCHED_AS_NULL, $ab) !== 1) {
				throw new GanzFehler(GanzFehler::KONFIG_INHALT);
			}
			$ab += strlen((string)$m[0]);
			if (isset($m['einfach'])) {
				$this->teile[] = ['t', strtr(substr($m['einfach'], 1, -1), ['\\\\' => '\\', "\\'" => "'"])];
			} elseif (isset($m['doppelt'])) {
				$innen = substr($m['doppelt'], 1, -1);
				// Variablen im Text wären Code
				$this->teile[] = preg_match('/(?<!\\\\)(?:\\\\\\\\)*(?:\$[A-Za-z_{]|\{\$)/', $innen) === 1 ? ['w', 'code'] : ['t', self::doppelt($innen)];
			} elseif (isset($m['zahl'])) {
				$this->teile[] = ['z', $m['zahl']];
			} elseif (isset($m['wort'])) {
				$this->teile[] = ['w', $m['wort']];
			} elseif (isset($m['zeichen'])) {
				if ($m['zeichen'] === '?>') {
					return;
				}
				$this->teile[] = ['s', $m['zeichen']];
			}
		}
	}

	private static function doppelt(string $t): string {
		return preg_replace_callback('/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]{1,6})\})/', static fn (array $m): string => match (true) {
			($m[4] ?? '') !== '' => (string)mb_chr((int)hexdec($m[4]), 'UTF-8'),
			($m[3] ?? '') !== '' => chr((int)hexdec($m[3])),
			($m[2] ?? '') !== '' => chr((int)octdec($m[2]) & 255),
			default => ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f"][$m[1] ?? ''] ?? ($m[1] ?? ''),
		}, $t) ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT);
	}

	private function ist(string $art, string $text, int $weiter = 0): bool {
		$t = $this->teile[$this->i + $weiter] ?? null;
		return $t !== null && $t[0] === $art && $t[1] === $text;
	}

	/**
	 * Eine Liste ab der jetzigen Stelle, danach steht der Zeiger hinter der schließenden Klammer
	 *
	 * @param string $oben Schlüssel der obersten Ebene, für ausgelassen()
	 * @return array<array-key, mixed>|null null = keine Liste
	 */
	private function liste(string $oben, int $tiefe): ?array {
		if ($this->ist('s', '[')) {
			$zu = ']';
			$this->i++;
		} elseif (isset($this->teile[$this->i]) && $this->teile[$this->i][0] === 'w' && strtolower($this->teile[$this->i][1]) === 'array' && $this->ist('s', '(', 1)) {
			$zu = ')';
			$this->i += 2;
		} else {
			return null;
		}
		if ($tiefe > self::TIEFE) {
			throw new GanzFehler(GanzFehler::KONFIG_INHALT);
		}
		$aus = [];
		while (!$this->ist('s', $zu)) {
			$ok = true;
			/** @var mixed $w */
			$w = $this->wert($oben, $tiefe, $ok);
			if ($this->ist('s', '=>')) {
				$this->i++;
				$k = is_int($w) || is_string($w) ? $w : null;
				$okWert = true;
				/** @var mixed $w */
				$w = $this->wert($oben === '' ? (string)$k : $oben, $tiefe, $okWert);
				if ($ok && $okWert && $k !== null) {
					/** @psalm-suppress MixedAssignment */
					$aus[$k] = $w;
				} else {
					$this->ausgelassen[] = substr($oben === '' ? (string)$k : $oben, 0, 100);
				}
			} elseif ($ok) {
				/** @psalm-suppress MixedAssignment */
				$aus[] = $w;
			} else {
				$this->ausgelassen[] = substr($oben, 0, 100);
			}
			if ($this->ist('s', ',')) {
				$this->i++;
			} elseif (!$this->ist('s', $zu)) {
				throw new GanzFehler(GanzFehler::KONFIG_INHALT);
			}
		}
		$this->i++;
		return $aus;
	}

	/**
	 * Ein Wert bis zum nächsten Komma, => oder Ende der Liste. $ok wird falsch, wenn es Code ist.
	 *
	 * @param-out bool $ok
	 * @return Wert
	 */
	private function wert(string $oben, int $tiefe, bool &$ok): string|int|float|bool|array|null {
		$liste = $this->liste($oben, $tiefe + 1);
		if ($liste !== null) {
			$w = $liste;
		} else {
			$t = $this->teile[$this->i] ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT);
			$minus = $t === ['s', '-'];
			if ($minus) {
				$this->i++;
				$t = $this->teile[$this->i] ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT);
			}
			$w = null;
			if ($t[0] === 't' && !$minus) {
				$w = $t[1];
			} elseif ($t[0] === 'z') {
				$w = str_starts_with(strtolower($t[1]), '0x') ? (int)hexdec($t[1])
					: (preg_match('/^0\d+$/D', $t[1]) === 1 ? (int)octdec($t[1]) : (ctype_digit($t[1]) ? (int)$t[1] : (float)$t[1]));
				$w = $minus ? -$w : $w;
			} elseif ($t[0] === 'w' && !$minus && in_array(strtolower($t[1]), ['true', 'false', 'null'], true)) {
				$w = ['true' => true, 'false' => false, 'null' => null][strtolower($t[1])];
			} else {
				$ok = false;
				$this->i--;
			}
			$this->i++;
		}
		if (!$this->ist('s', ',') && !$this->ist('s', '=>') && !$this->ist('s', ']') && !$this->ist('s', ')')) {
			// Ausdruck: alles bis zum Ende dieses Eintrags überspringen
			$ok = false;
			$offen = 0;
			while (true) {
				$t = $this->teile[$this->i] ?? throw new GanzFehler(GanzFehler::KONFIG_INHALT);
				if ($t[0] === 's') {
					if ($offen === 0 && in_array($t[1], [',', '=>', ']', ')'], true)) {
						break;
					}
					$offen += match ($t[1]) {
						'(', '[', '{' => 1,
						')', ']', '}' => -1,
						default => 0,
					};
				}
				$this->i++;
			}
		}
		return $w;
	}
}
