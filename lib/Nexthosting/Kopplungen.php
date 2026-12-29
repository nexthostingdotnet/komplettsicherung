<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Nexthosting;

use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Begonnene Kopplungen, bis der Browser zurückkommt. Liegen in der Datenbank statt in der Sitzung, weil zwischen Klick und
 * Rücksprung Wochen liegen können (Überweisung). Vom state und vom Browser-Merkmal steht hier nur die Prüfsumme.
 *
 * @psalm-type Kopplung = array{
 *     kopplung: string,
 *     state: string,
 *     pruefwert: string,
 *     adresse: string,
 *     seit: int,
 *     nutzer: string,
 *     browser: string,
 *     code: string,
 *     gruende: list<string>,
 *     code_seit: int,
 *     nochmal_ab: int
 * }
 * @psalm-api
 */
class Kopplungen {
	private const FACH = 'nexthosting_kopplungen';
	private const VERBRAUCHT = 'nexthosting_verbraucht';
	/** Vorgabe der Schnittstelle: 60 Tage */
	private const BEHALTEN = 5184000;
	/** Ein zweiter Klick auf „Verbinden“ darf die erste, vielleicht schon bezahlte Kopplung nicht verdrängen */
	private const HOECHSTENS = 5;
	/** So lange nimmt der Shop denselben Code nach einem Ausfall des Speichers noch einmal an */
	private const CODE_BEHALTEN = 900;

	public function __construct(
		private Ablagefach $fach,
		private ITimeFactory $zeit,
	) {
	}

	/** @return list<Kopplung> neueste zuerst, ohne abgelaufene */
	public function alle(): array {
		/** @var list<Kopplung> $alle */
		$alle = $this->fach->lesen(self::FACH, true) ?? [];
		$ab = $this->zeit->getTime() - self::BEHALTEN;
		return array_values(array_filter($alle, static fn (array $k): bool => $k['seit'] > $ab));
	}

	public function anlegen(string $kopplung, #[\SensitiveParameter] string $state, #[\SensitiveParameter] string $pruefwert, string $adresse, string $nutzer, #[\SensitiveParameter] string $browser): void {
		$neu = [
			'kopplung' => $kopplung,
			'state' => self::summe($state),
			'pruefwert' => $pruefwert,
			'adresse' => $adresse,
			'seit' => $this->zeit->getTime(),
			'nutzer' => $nutzer,
			'browser' => $browser === '' ? '' : self::summe($browser),
			'code' => '',
			'gruende' => [],
			'code_seit' => 0,
			'nochmal_ab' => 0,
		];
		$this->merken(array_slice([$neu, ...$this->alle()], 0, self::HOECHSTENS));
	}

	/** @return Kopplung|null Vergleicht immer mit allen, damit die Dauer nichts über den state verrät. */
	public function mitState(#[\SensitiveParameter] string $state): ?array {
		$summe = self::summe($state);
		$treffer = null;
		foreach ($this->alle() as $k) {
			if (hash_equals($k['state'], $summe)) {
				$treffer = $k;
			}
		}
		return $treffer;
	}

	/** @return Kopplung|null Kopplung, deren Code nach einem Ausfall noch einmal eingelöst werden darf */
	public function mitCode(): ?array {
		foreach ($this->alle() as $k) {
			if ($k['code'] !== '' && $k['code_seit'] > $this->zeit->getTime() - self::CODE_BEHALTEN) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Code für einen weiteren Versuch behalten (leer: verwerfen), samt offener Rückfragen aus dem Rücksprung.
	 *
	 * @param Kopplung $kopplung
	 * @param list<string> $gruende
	 * @return Kopplung
	 */
	public function codeMerken(#[\SensitiveParameter] array $kopplung, #[\SensitiveParameter] string $code, array $gruende = [], int $nochmalAb = 0): array {
		$neu = $kopplung;
		$neu['gruende'] = $gruende;
		$neu['code_seit'] = $code === '' ? 0 : ($code === $kopplung['code'] ? $kopplung['code_seit'] : $this->zeit->getTime());
		$neu['code'] = $code;
		$neu['nochmal_ab'] = $code === '' ? 0 : $nochmalAb;
		$this->merken(array_map(static fn (array $k): array => $k['kopplung'] === $neu['kopplung'] ? $neu : $k, $this->alle()));
		return $neu;
	}

	/**
	 * Kopplung ist zu Ende; ihr state gilt nie wieder.
	 *
	 * @param Kopplung $kopplung
	 */
	public function verbrauchen(#[\SensitiveParameter] array $kopplung): void {
		$this->merken(array_values(array_filter($this->alle(), static fn (array $k): bool => $k['kopplung'] !== $kopplung['kopplung'])));
		$this->fach->schreiben(self::VERBRAUCHT, ['state' => $kopplung['state']]);
	}

	/** Gehört der state zur zuletzt beendeten Kopplung? Dann war es ein Doppelklick oder „Neu laden“, kein fremder Aufruf. */
	public function geradeVerbraucht(#[\SensitiveParameter] string $state): bool {
		$alt = Feld::text($this->fach->lesen(self::VERBRAUCHT) ?? [], 'state');
		return $alt !== null && hash_equals($alt, self::summe($state));
	}

	public function verwerfen(): void {
		$this->fach->loeschen(self::FACH);
	}

	public function leeren(): void {
		$this->verwerfen();
		$this->fach->loeschen(self::VERBRAUCHT);
	}

	public static function summe(#[\SensitiveParameter] string $wert): string {
		return hash('sha256', $wert);
	}

	/** @param list<Kopplung> $alle */
	private function merken(#[\SensitiveParameter] array $alle): void {
		if ($alle === []) {
			$this->fach->loeschen(self::FACH);
			return;
		}
		$this->fach->schreiben(self::FACH, $alle, true);
	}
}
