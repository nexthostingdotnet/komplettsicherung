<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

/**
 * Welche Stände bleiben (Plan 4). Gezählt werden Tage, Wochen und Monate, aus denen es Stände gibt, nicht Kalendertage bis heute:
 * Nach einer langen Pause oder bei falsch gehender Uhr löscht die App deshalb nicht alles.
 */
final class Aufbewahrung {
	/** So viele vollständige Stände bleiben immer. Gibt es weniger heile, bleiben dafür die neuesten der übrigen: Vielleicht lassen sie sich noch heilen */
	public const MINDESTENS = 3;

	/**
	 * @param list<array{id: string, zeit: int, vollstaendig: bool, beschaedigt: bool, lesbar: bool, zukunft: bool, ...}> $staende
	 * @param array{tage: int, wochen: int, monate: int} $regeln
	 * @param list<string> $aufgegeben unlesbare Stände, deren Frist um ist (Unerreichbar): Für sie gelten die Regeln wie für beschädigte
	 * @return array{loeschen: list<string>, unlesbar: int, zukunft: int, heil: int} andere unlesbare und zukünftige zählen nicht mit und bleiben; heil = so vielen fehlt am Ziel nichts
	 */
	public static function auswaehlen(array $staende, array $regeln, \DateTimeZone $zone, array $aufgegeben = []): array {
		$unlesbar = 0;
		$zukunft = 0;
		$gut = [];
		foreach ($staende as $s) {
			if (!$s['lesbar'] && !in_array($s['id'], $aufgegeben, true)) {
				$unlesbar++;
			} elseif ($s['zukunft']) {
				$zukunft++;
			} else {
				// Fehlt inzwischen am Ziel etwas, darf er keinen heilen verdrängen
				$s['vollstaendig'] = $s['vollstaendig'] && !$s['beschaedigt'];
				$gut[] = $s;
			}
		}
		usort($gut, static fn (array $a, array $b): int => [$b['zeit'], $b['id']] <=> [$a['zeit'], $a['id']]);

		$bleibt = [];
		if ($gut !== []) {
			$bleibt[$gut[0]['id']] = true;
		}
		$heil = 0;
		$raenge = [[], [], []];
		foreach ($gut as $s) {
			$heil += $s['beschaedigt'] ? 0 : 1;
			$raenge[$s['vollstaendig'] ? 0 : ($s['beschaedigt'] ? 2 : 1)][] = $s['id'];
		}
		foreach (array_slice(array_merge(...$raenge), 0, self::MINDESTENS) as $id) {
			$bleibt[$id] = true;
		}
		foreach (['Y-m-d' => $regeln['tage'], 'o-W' => $regeln['wochen'], 'Y-m' => $regeln['monate']] as $form => $zahl) {
			$abschnitte = [];
			foreach ($gut as $s) {
				$k = (new \DateTimeImmutable('@' . $s['zeit']))->setTimezone($zone)->format($form);
				if (!isset($abschnitte[$k])) {
					if (count($abschnitte) >= $zahl) {
						break;
					}
					$abschnitte[$k] = $s;
				} elseif ($s['vollstaendig'] && !$abschnitte[$k]['vollstaendig']) {
					// Je Abschnitt der neueste vollständige; ein unvollständiger nur, wenn es keinen anderen gibt
					$abschnitte[$k] = $s;
				}
			}
			foreach ($abschnitte as $s) {
				$bleibt[$s['id']] = true;
			}
		}
		$loeschen = [];
		foreach ($gut as $s) {
			if (!isset($bleibt[$s['id']])) {
				$loeschen[] = $s['id'];
			}
		}
		return ['loeschen' => $loeschen, 'unlesbar' => $unlesbar, 'zukunft' => $zukunft, 'heil' => $heil];
	}
}
