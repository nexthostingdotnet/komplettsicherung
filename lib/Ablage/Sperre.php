<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Ablage;

use OCA\Komplettsicherung\Db\Zeile;
use OCA\Komplettsicherung\Lauf\Konfig;
use OCA\Komplettsicherung\Lauf\Stoppuhr;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * sperre.json am Ziel: wer gerade schreibt. Läuft nach 30 Minuten ohne Erneuerung ab.
 *
 * Die Uhren zweier Server können auseinandergehen, und die des Ziels kennen nicht alle Speicher. Scheint die Sperre abgelaufen oder stammt sie
 * aus der Zukunft, zählt deshalb, wie lange sie sich nach der eigenen Uhr nicht mehr geändert hat: Wer arbeitet, erneuert sie alle fünf
 * Minuten. Erst wenn sie älter als ein Tag ist, gilt sie ohne Hinsehen als liegen geblieben; so weit geht keine Uhr falsch, die jemand stellt.
 *
 * Eigen ist eine Sperre nur, wenn ihre Zufallsmarke hier gemerkt ist. Eine geklonte Nextcloud mit gleichem Schlüssel hält sich
 * deshalb nicht für den Inhaber.
 */
class Sperre {
	private const GILT = 1800;
	private const ERNEUERN = 300;
	private const UHR_SPIEL = 300;
	/** So lange muss sich eine scheinbar abgelaufene Sperre nicht geändert haben */
	private const RUHE = 900;
	private const SICHER_ALT = 86400;

	private ?string $marke = null;
	private int $erneuert = 0;
	private Stoppuhr $seit;
	private bool $gehalten = false;
	/** Am Ziel passt nicht einmal mehr die Sperre hin */
	private bool $ohneDatei = false;

	public function __construct(
		private AblageZugang $zugang,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
		$this->seit = new Stoppuhr();
	}

	/**
	 * Lässt sich eine alte Sperre nicht überschreiben (Papierkorb am Ziel voll), geht der Lauf ohne sie weiter: Sichern hängt nur an,
	 * und gelöscht wird nur, wenn gehalten() stimmt.
	 *
	 * Liegt dort keine, und auch für eine neue ist kein Platz mehr, muss trotzdem gelöscht werden dürfen, sonst bliebe das Ziel für immer voll. Auch
	 * ein anderer kann dann keine schreiben. Sobald etwas gelöscht ist, kommt sie nach (knapp()).
	 *
	 * @return bool false = die eigene Sperre lag nicht mehr am Ziel, dazwischen kann ein anderer dort gearbeitet haben
	 * @throws AblageFehler BELEGT
	 */
	public function nehmen(): bool {
		$dort = $this->lesen();
		if ($dort !== null && !$this->eigen($dort['marke']) && $this->gilt($dort)) {
			throw new AblageFehler(AblageFehler::BELEGT, Namen::SPERRE);
		}
		$durchgehend = $dort !== null && $this->eigen($dort['marke']);
		$marke = bin2hex(random_bytes(16));
		$alte = $this->konfig->feld('sperre_marke');
		$this->konfig->feldMerken('sperre_marke', array_slice([$marke, ...array_values($alte)], 0, 3));
		$this->marke = $marke;
		if (!$this->schreiben($marke)) {
			$this->konfig->feldMerken('sperre_marke', $alte);
			$this->marke = $durchgehend ? $dort['marke'] : null;
			return $durchgehend;
		}
		$this->marke = null;
		$this->gehalten = false;
		// Zwei gleichzeitige Schreiber: Wer zuletzt schrieb, gewinnt, der andere sieht es hier
		if (($this->lesen()['marke'] ?? null) !== ($this->ohneDatei ? null : $marke)) {
			throw new AblageFehler(AblageFehler::BELEGT, Namen::SPERRE);
		}
		$this->konfig->feldMerken('sperre_marke', [$marke]);
		$this->konfig->feldMerken('sperre_fremd', []);
		$this->marke = $marke;
		$this->gehalten = true;
		return $durchgehend;
	}

	/** Steht unsere Sperre frisch am Ziel? Nur dann darf dort gelöscht werden. */
	public function gehalten(): bool {
		return $this->gehalten;
	}

	/** Unsere Sperre fehlt noch am Ziel, weil sie nicht hinpasst: nur in kleinen Stücken löschen und dazwischen erneuern() */
	public function knapp(): bool {
		return $this->ohneDatei;
	}

	/**
	 * Alle fünf Minuten erneuern; vorher nachsehen, ob sie noch uns gehört.
	 *
	 * @throws AblageFehler BELEGT, wenn jemand anders übernommen hat
	 */
	public function erneuern(): void {
		$abstand = $this->ohneDatei ? 1 : self::ERNEUERN;
		if ($this->marke === null || ($this->zeit->getTime() - $this->erneuert < $abstand && $this->seit->vergangen() < $abstand)) {
			return;
		}
		$dort = $this->lesen();
		if ($dort !== null && $dort['marke'] !== $this->marke) {
			$this->marke = null;
			$this->gehalten = $this->ohneDatei = false;
			throw new AblageFehler(AblageFehler::BELEGT, Namen::SPERRE);
		}
		$this->schreiben($this->marke);
	}

	/** @throws ZielFehler VOLL, wenn sie liegen bleibt; sie läuft dann von selbst ab */
	public function freigeben(): void {
		$this->gehalten = $this->ohneDatei = false;
		$dort = $this->lesen();
		if ($dort !== null && $this->eigen($dort['marke'])) {
			if ($this->konfig->nurAnhaengen()) {
				if (!$this->schreiben($dort['marke'], 0)) {
					throw new ZielFehler(ZielFehler::VOLL);
				}
			} else {
				$this->zugang->ablage()->ziel->loeschen(Namen::SPERRE);
			}
		}
		$this->marke = null;
	}

	private function eigen(string $marke): bool {
		return in_array($marke, $this->konfig->feld('sperre_marke'), true);
	}

	/** @param array{marke: string, zeit: int} $dort */
	private function gilt(array $dort): bool {
		$jetzt = $this->zeit->getTime();
		$alter = $jetzt - $dort['zeit'];
		if ($alter >= self::SICHER_ALT) {
			return false;
		}
		$fremd = $this->konfig->feld('sperre_fremd');
		$stand = $dort['marke'] . ':' . $dort['zeit'];
		$seit = Zeile::intOderNull($fremd, 'seit');
		if (Zeile::str($fremd, 'stand') !== $stand || $seit === null) {
			$this->konfig->feldMerken('sperre_fremd', ['stand' => $stand, 'seit' => $jetzt]);
			return true;
		}
		// abs(): Wurde die eigene Uhr dazwischen zurückgestellt, sagt der Merker nichts mehr
		$ruht = abs($jetzt - $seit);
		return $alter >= self::GILT ? $ruht < self::RUHE : ($alter >= -self::UHR_SPIEL || $ruht < self::GILT);
	}

	/** @return bool false = dort liegt schon eine, und das Ziel lässt weder Überschreiben noch Löschen zu */
	private function schreiben(string $marke, ?int $zeit = null): bool {
		$jetzt = $this->zeit->getTime();
		$ziel = $this->zugang->ablage()->ziel;
		$this->erneuert = $jetzt;
		$this->seit->neu();
		$text = json_encode(['marke' => $marke, 'zeit' => $zeit ?? $jetzt], JSON_THROW_ON_ERROR);
		$this->ohneDatei = false;
		if (!$this->passt($text)) {
			if ($this->konfig->nurAnhaengen()) {
				if ($ziel->groesse(Namen::SPERRE) === null) {
					throw new ZielFehler(ZielFehler::VOLL);
				}
				$this->gehalten = false;
				return false;
			}
			if ($ziel->groesse(Namen::SPERRE) !== null) {
				// Eine Datei zu ersetzen, braucht oft Platz für beide. Sie zu löschen, nur Platz im Papierkorb
				try {
					$ziel->loeschen(Namen::SPERRE);
				} catch (ZielFehler $e) {
					if ($e->getMessage() !== ZielFehler::VOLL) {
						throw $e;
					}
					$this->gehalten = false;
					return false;
				}
			}
			$this->ohneDatei = !$this->passt($text);
		}
		$this->gehalten = true;
		return true;
	}

	private function passt(string $text): bool {
		try {
			$this->zugang->ablage()->ziel->schreiben(Namen::SPERRE, $text);
			return true;
		} catch (ZielFehler $e) {
			if ($e->getMessage() !== ZielFehler::VOLL) {
				throw $e;
			}
			return false;
		}
	}

	/** @return array{marke: string, zeit: int}|null null = keine (oder unbrauchbare) Sperre */
	private function lesen(): ?array {
		try {
			$d = Zeile::ausJson($this->zugang->ablage()->lesen(Namen::SPERRE, 4096), 3);
		} catch (AblageFehler) {
			return null;
		}
		$marke = Zeile::str($d, 'marke');
		$zeit = Zeile::intOderNull($d, 'zeit');
		return preg_match('/\A[0-9a-f]{32}\z/', $marke) !== 1 || $zeit === null ? null : ['marke' => $marke, 'zeit' => $zeit];
	}
}
