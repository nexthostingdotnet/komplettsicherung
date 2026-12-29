<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Ganz;

use OCA\Komplettsicherung\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/** Führt nach dem Umschalten occ in einem eigenen Prozess aus: Der jetzige kennt noch die alte Nextcloud. */
class Nachlauf {
	/** @psalm-api */
	public function __construct(
		private IAppConfig $config,
		private IAppManager $apps,
		private LoggerInterface $logger,
	) {
	}

	/** @return bool false = der Admin muss „occ upgrade“ selbst ausführen */
	public function upgrade(string $wurzel): bool {
		$ende = $this->occ($wurzel, ['upgrade', '--no-interaction']);
		// 3 = schon auf dem neuesten Stand
		if ($ende !== null && $ende !== 0 && $ende !== 3) {
			$this->logger->warning('Rückholung: occ upgrade endete mit Code {code}', ['app' => Application::APP_ID, 'code' => $ende]);
		}
		return $ende === 0 || $ende === 3;
	}

	/**
	 * Dateicache der Nutzer nachziehen, bei denen sich während der Sicherung etwas geändert hat: Die Datenbank stammt vom Beginn der
	 * Sicherung, eine danach hochgeladene oder verschobene Datei wäre zwar wieder da, aber unsichtbar.
	 *
	 * @param list<string> $nutzer ['*'] = alle
	 */
	public function abgleichen(string $wurzel, array $nutzer): void {
		if ($nutzer === []) {
			return;
		}
		$ende = $this->occ($wurzel, ['files:scan', '--quiet', '--no-interaction', '--home-only', ...($nutzer === ['*'] ? ['--all'] : ['--', ...$nutzer])]);
		if ($ende !== 0) {
			$this->logger->warning('Rückholung: Dateien wurden nicht neu eingelesen, bitte „occ files:scan --all“ ausführen', ['app' => Application::APP_ID, 'code' => $ende]);
		}
	}

	/**
	 * @param list<string> $argumente
	 * @return int|null Rückgabewert, null = nicht möglich
	 */
	private function occ(string $wurzel, array $argumente): ?int {
		if (PHP_SAPI !== 'cli' || !function_exists('proc_open')) {
			return null;
		}
		$umgebung = getenv();
		unset($umgebung['NC_maintenance']);
		$rohre = [];
		$p = @proc_open([PHP_BINARY, '-d', 'memory_limit=512M', $wurzel . '/occ', ...$argumente],
			[0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $rohre, $wurzel, $umgebung);
		return is_resource($p) ? proc_close($p) : null;
	}

	/** Läuft Cron wirklich über die Kommandozeile? */
	public function cronAktiv(): bool {
		return $this->config->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron' && $this->apps->isEnabledForAnyone(Application::APP_ID);
	}
}
