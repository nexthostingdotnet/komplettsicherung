<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Krypto\Hauptschluessel;
use OCA\Komplettsicherung\Krypto\Notfallschluessel;
use OCA\Komplettsicherung\Krypto\Schluesselfach;
use OCA\Komplettsicherung\Krypto\Umschlag;

/**
 * kopf.json: Klartext mit Format, Ablage-ID und Schlüsselfächern. Ein Prüfwert mit abgeleitetem Schlüssel zeigt, ob jemand
 * die Datei am Ziel verändert hat (prüfbar erst, wenn der Hauptschlüssel offen ist).
 *
 * Jeder Schlüsselwechsel erhöht die laufende Nummer, sie geht in den Prüfwert ein. So fällt auf, wenn am Ziel eine echte, aber ältere
 * Fassung liegt, in der ein ersetzter Notfallschlüssel oder ein altes Passwort noch gilt.
 *
 * Genau ein Server schreibt in die Ablage: der Besitzer. Er steht hier mit einem Zufallswert, sein Name daneben verschlüsselt. Auch
 * ein Wechsel erhöht die Nummer; der frühere Besitzer sieht ihn vor seinem nächsten Lauf und hört auf.
 */
final class Kopf {
	public const FORMAT = 1;
	public const HOECHSTENS = 65536;
	private const FAECHER_HOECHSTENS = 16;
	/** So viele Fächer einer Art werden probiert; bei Passwörtern kostet jeder Versuch Sekunden */
	private const VERSUCHE = 4;
	private const NUMMER_HOECHSTENS = 1000000000;
	private const ANGABEN_HOECHSTENS = 2000;

	/** @param list<Schluesselfach> $faecher */
	private function __construct(
		private string $ablageId,
		private int $angelegt,
		private int $nummer,
		private array $faecher,
		private string $besitzer,
		private string $angaben,
		private string $pruefwert,
	) {
	}

	/**
	 * @param list<Schluesselfach> $faecher
	 * @param string $besitzer Zufallswert des Servers, der schreiben darf; leer = keiner
	 * @param string $angaben sein Name und seit wann, verschlüsselt
	 */
	public static function neu(string $ablageId, int $angelegt, array $faecher, Hauptschluessel $haupt, int $nummer = 1, string $besitzer = '', string $angaben = ''): self {
		$k = new self($ablageId, $angelegt, $nummer, $faecher, $besitzer, $angaben, '');
		$k->pruefwert = $k->rechne($haupt);
		return $k;
	}

	/** @throws AblageFehler */
	public static function lesen(string $json): self {
		$d = strlen($json) <= self::HOECHSTENS ? json_decode($json, true, 6) : null;
		if (!is_array($d)) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::KOPF);
		}
		if (($d['format'] ?? null) !== self::FORMAT) {
			throw new AblageFehler(is_int($d['format'] ?? null) ? AblageFehler::FORMAT : AblageFehler::BESCHAEDIGT, Namen::KOPF);
		}
		$id = $d['ablage'] ?? null;
		$angelegt = $d['angelegt'] ?? null;
		$nummer = $d['nummer'] ?? null;
		$faecher = $d['faecher'] ?? null;
		$pruefwert = $d['pruefwert'] ?? null;
		$besitzer = $d['besitzer'] ?? '';
		$angaben = $d['angaben'] ?? '';
		if (!is_string($id) || !Namen::istId($id) || !is_int($angelegt) || !is_int($nummer) || $nummer < 1 || $nummer > self::NUMMER_HOECHSTENS
			|| !is_array($faecher) || count($faecher) > self::FAECHER_HOECHSTENS || !is_string($pruefwert)
			|| !is_string($besitzer) || ($besitzer !== '' && !self::istBesitzer($besitzer)) || !is_string($angaben) || strlen($angaben) > self::ANGABEN_HOECHSTENS) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::KOPF);
		}
		$aus = [];
		/** @var mixed $f */
		foreach ($faecher as $f) {
			try {
				$aus[] = Schluesselfach::ausArray(is_array($f) ? $f : []);
			} catch (AblageFehler) {
				// Ein untergeschobenes oder beschädigtes Fach darf die heilen nicht unbrauchbar machen; am Prüfwert fällt es auf
			}
		}
		if ($aus === []) {
			throw new AblageFehler(AblageFehler::BESCHAEDIGT, Namen::KOPF);
		}
		return new self($id, $angelegt, $nummer, $aus, $besitzer, $angaben, $pruefwert);
	}

	public function text(): string {
		return json_encode($this->inhalt() + ['pruefwert' => $this->pruefwert], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
	}

	public function ablageId(): string {
		return $this->ablageId;
	}

	public function angelegt(): int {
		return $this->angelegt;
	}

	public function nummer(): int {
		return $this->nummer;
	}

	public static function istBesitzer(string $wert): bool {
		return preg_match('/\A[0-9a-f]{32}\z/', $wert) === 1;
	}

	/** Zufallswert des Servers, der schreiben darf; leer = keiner */
	public function besitzer(): string {
		return $this->besitzer;
	}

	/**
	 * Undurchsichtiger Wert dafür, wer die Ablage seit wann führt. Ändert sich bei jeder Übernahme, nicht beim Wechsel der Schlüssel, und
	 * verrät die Kennung des Servers nicht.
	 */
	public function besitzstand(): string {
		return substr(hash('sha256', 'besitzstand|' . $this->ablageId . '|' . $this->besitzer . '|' . $this->angaben), 0, 32);
	}

	/** @return array{name: string, seit: int} leer und 0, wenn nichts Lesbares da steht */
	public function besitzerAngaben(Hauptschluessel $haupt): array {
		$daten = base64_decode($this->angaben, true);
		try {
			$d = $daten === false || $daten === '' ? [] : Zeile::ausJson((new Umschlag($haupt))->oeffnen(Umschlag::BESITZER, $this->ablageId . '|' . $this->besitzer, $daten, 4096), 3);
		} catch (AblageFehler) {
			$d = [];
		}
		return ['name' => Zeile::str($d, 'name'), 'seit' => Zeile::int($d, 'seit')];
	}

	/** Fassung mit einem neuen Besitzer. Die Nummer liegt über $nach, damit sie überall als die neuere gilt */
	public function mitBesitzer(string $wert, string $name, int $seit, Hauptschluessel $haupt, int $nach = 0): self {
		$angaben = base64_encode((new Umschlag($haupt))->schliessen(Umschlag::BESITZER, $this->ablageId . '|' . $wert, json_encode(['name' => $name, 'seit' => $seit], JSON_THROW_ON_ERROR)));
		return self::neu($this->ablageId, $this->angelegt, $this->faecher, $haupt, max($this->nummer, $nach) + 1, $wert, $angaben);
	}

	public function hatPasswort(): bool {
		return $this->faecherDer(Schluesselfach::PASSWORT) !== [];
	}

	/** Unverändert seit dem Schreiben? */
	public function echt(Hauptschluessel $haupt): bool {
		return hash_equals($this->rechne($haupt), $this->pruefwert);
	}

	/**
	 * Hauptschlüssel mit dem Notfallschlüssel oder dem Passwort öffnen. Am Ziel können Fächer untergeschoben sein, deshalb wird jedes
	 * der Art probiert. Der gelieferte Kopf hat einen neuen Prüfwert: Hat jemand an kopf.json gedreht, das richtige Fach aber heil
	 * gelassen, darf die Rettung nicht scheitern. Fächer derselben Art, die nicht passten, fehlen darin.
	 *
	 * @return array{haupt: Hauptschluessel, kopf: self}
	 * @throws AblageFehler SCHLUESSEL
	 */
	public function oeffnen(#[\SensitiveParameter] Notfallschluessel|string $geheim): array {
		$art = $geheim instanceof Notfallschluessel ? Schluesselfach::NOTFALL : Schluesselfach::PASSWORT;
		foreach (array_slice($this->faecherDer($art), 0, self::VERSUCHE) as $fach) {
			try {
				$haupt = $fach->oeffnen($geheim, $this->ablageId);
			} catch (AblageFehler) {
				continue;
			}
			if ($this->echt($haupt)) {
				return ['haupt' => $haupt, 'kopf' => $this];
			}
			// Der Nummer einer veränderten Datei ist nicht zu trauen: eine riesige ließe keinen Schlüsselwechsel mehr zu. Dem Besitzer auch nicht
			return ['haupt' => $haupt, 'kopf' => self::neu($this->ablageId, $this->angelegt, $this->mit($art, $fach), $haupt, min($this->nummer, 1000000))];
		}
		throw new AblageFehler(AblageFehler::SCHLUESSEL);
	}

	/**
	 * Nächste Fassung mit ausgetauschtem Fach (null = Fach entfernen).
	 *
	 * @param Schluesselfach::NOTFALL|Schluesselfach::PASSWORT $art
	 */
	public function mitFach(string $art, ?Schluesselfach $neu, Hauptschluessel $haupt): self {
		return self::neu($this->ablageId, $this->angelegt, $this->mit($art, $neu), $haupt, $this->nummer + 1, $this->besitzer, $this->angaben);
	}

	/** Gleicher Inhalt als nächste Fassung */
	public function weiter(Hauptschluessel $haupt): self {
		return self::neu($this->ablageId, $this->angelegt, $this->faecher, $haupt, $this->nummer + 1, $this->besitzer, $this->angaben);
	}

	/** @return list<Schluesselfach> */
	private function mit(string $art, ?Schluesselfach $neu): array {
		$faecher = array_values(array_filter($this->faecher, static fn (Schluesselfach $f): bool => $f->art() !== $art));
		return $neu === null ? $faecher : [...$faecher, $neu];
	}

	/** @return list<Schluesselfach> */
	private function faecherDer(string $art): array {
		return array_values(array_filter($this->faecher, static fn (Schluesselfach $f): bool => $f->art() === $art));
	}

	/** @return array<string, mixed> */
	private function inhalt(): array {
		return [
			'format' => self::FORMAT,
			'ablage' => $this->ablageId,
			'angelegt' => $this->angelegt,
			'nummer' => $this->nummer,
			'besitzer' => $this->besitzer,
			'angaben' => $this->angaben,
			'faecher' => array_map(static fn (Schluesselfach $f): array => $f->alsArray(), $this->faecher),
		];
	}

	private function rechne(Hauptschluessel $haupt): string {
		return bin2hex(sodium_crypto_generichash(json_encode($this->inhalt(), JSON_THROW_ON_ERROR), $haupt->ableiten(Hauptschluessel::KOPF), 32));
	}
}
