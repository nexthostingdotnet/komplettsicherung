<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Ruft das echte occ oder cron.php einer Testinstanz auf, für Nextcloud und die App um so viele Sekunden verstellt, wie in $K/not/uhr-<instanz> steht
 * (fehlt die Datei: gar nicht). Als Nutzer nc:
 *   php uhr.php <instanz> occ <befehl> …
 *   php uhr.php <instanz> cron [<job-klasse>]
 * time() bleibt sonst echt. Damit stimmen Signaturen für S3 und Zeitstempel der Dateien, und ein Wert unter null spielt vergangene Wochen nach.
 */

$instanz = $argv[1] ?? '';
$was = $argv[2] ?? '';
if (preg_match('/\Aksg[1-4]\z/', $instanz) !== 1 || !in_array($was, ['occ', 'cron'], true)) {
	exit("php uhr.php <ksg1..4> occ|cron …\n");
}
$web = "/srv/nc/$instanz/web";
chdir($web);
$argv = $_SERVER['argv'] = [$was, ...array_slice($argv, 3)];
$argc = $_SERVER['argc'] = count($argv);
$vor = (int)@file_get_contents("/srv/nc-dev/ksg/not/uhr-$instanz");
require $web . '/lib/versioncheck.php';
if ($was === 'occ') {
	// console.php setzt es selbst noch einmal, base.php braucht es aber schon
	define('OC_CONSOLE', 1);
}
require_once $web . '/lib/base.php';
if ($vor !== 0) {
	// occ-Befehle und ganze Rückholung rechnen Wartezeiten und Alter mit time() aus; dort gilt dieselbe Uhr
	foreach (['Command', 'Rueckholung\\Ganz'] as $raum) {
		eval('namespace OCA\Komplettsicherung\\' . $raum . '; function time(): int { return \time() + ' . $vor . '; }');
	}
	$uhr = new class($vor) extends \OC\AppFramework\Utility\TimeFactory {
		public function __construct(
			private int $vor,
		) {
			parent::__construct();
		}
		public function getTime(): int {
			return time() + $this->vor;
		}
		public function getDateTime(string $time = 'now', ?\DateTimeZone $timezone = null): \DateTime {
			return $time === 'now' ? (new \DateTime('@' . $this->getTime()))->setTimezone($timezone ?? new \DateTimeZone('UTC')) : new \DateTime($time, $timezone);
		}
		public function now(): \DateTimeImmutable {
			// mit Mikrosekunden: Daraus zählt Nextcloud seine Kennungen, bei ganzen Sekunden gehen sie ihm aus
			return parent::now()->modify(($this->vor < 0 ? '' : '+') . $this->vor . ' seconds');
		}
	};
	\OC::$server->registerService(\OCP\AppFramework\Utility\ITimeFactory::class, static fn () => $uhr);
	\OC::$server->registerService(\OC\AppFramework\Utility\TimeFactory::class, static fn () => $uhr);
}
require $web . ($was === 'occ' ? '/console.php' : '/cron.php');
