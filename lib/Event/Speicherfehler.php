<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Event;

use OCA\Komplettsicherung\Ablage\AblageFehler;
use OCP\EventDispatcher\Event;

/**
 * Ein Lauf ist an einem Fehler des Speicherziels gescheitert oder wartet deswegen auf den nächsten Versuch, oder das Ziel hat beim
 * Auflisten der Sicherungen den Zugang abgelehnt. Kommt, bevor der Lauf verbucht oder der Fehler gezeigt ist: Ein Empfänger, der mehr weiß, kann den Grund nennen. Ein Ziel, das nur gerade kein Löschen zulässt, ist kein Fehler und löst das nicht aus.
 *
 * @psalm-api
 */
class Speicherfehler extends Event {
	/** @var AblageFehler::*|null */
	private ?string $grund = null;

	/** @param string $code ZielFehler::* */
	public function __construct(
		private string $code,
		private bool $voruebergehend,
	) {
		parent::__construct();
	}

	public function code(): string {
		return $this->code;
	}

	/**
	 * Ein Empfänger weiß mehr als das Ziel: Statt „fehlende Rechte“ steht dann dieser Code beim Lauf, und er versucht es nicht noch einmal.
	 *
	 * @param AblageFehler::* $code
	 */
	public function begruenden(string $code): void {
		$this->grund = $code;
	}

	/** @return AblageFehler::*|null */
	public function grund(): ?string {
		return $this->grund;
	}

	/** Der Lauf versucht es von selbst noch einmal */
	public function voruebergehend(): bool {
		return $this->voruebergehend;
	}
}
