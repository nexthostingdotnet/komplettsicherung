<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Event;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/** Schickt Ereignisse ab. Ein Fehler beim Empfänger darf weder einen Lauf noch das Entfernen aufhalten. */
class Bote {
	public function __construct(
		private IEventDispatcher $verteiler,
		private LoggerInterface $log,
	) {
	}

	public function schicken(Event $ereignis): void {
		try {
			$this->verteiler->dispatchTyped($ereignis);
		} catch (\Throwable $e) {
			$this->log->error('Empfänger eines Ereignisses gescheitert: {art} in {datei}:{zeile}', ['app' => 'komplettsicherung',
				'art' => $e::class, 'datei' => basename($e->getFile()), 'zeile' => $e->getLine()]);
		}
	}
}
