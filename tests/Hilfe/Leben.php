<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Hilfe;

/** Nach dem „Tod“ des Prozesses wirkt nichts mehr, weder am Ziel noch in der Datenbank, auch nicht aus catch und finally. */
final class Leben {
	public bool $tot = false;

	public function sterben(): never {
		$this->tot = true;
		throw new Tod('tot');
	}

	public function pruefen(): void {
		if ($this->tot) {
			throw new Tod('tot');
		}
	}
}
