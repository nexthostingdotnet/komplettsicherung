<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Rückholung der ganzen Nextcloud an einer echten Test-Nextcloud ausprobieren, mit Blöcken als Dateien statt der Ablage:
 *   php ganz.php <web-ordner> <ablage> sichern                       Dateien, Apps, Themes, Datenbank, Konfiguration; nennt die ID
 *   php ganz.php <web-ordner> <ablage> occ <argumente …>             occ komplettsicherung:wiederherstellen mit dieser Ablage
 *   … mit TOETEN=<schritt>[:<n>]                                      kill -9 beim (n-ten) Beginn dieses Schritts; mit WERFEN=1 stattdessen ein Fehler
 *   php ganz.php <web-ordner> <ablage> auftrag <stand> [--alle-abmelden]  Auftrag wie von der Verwaltungsseite anlegen
 *   php ganz.php <web-ordner> <ablage> cron                          cron.php mit dieser Ablage
 */

use OCA\Komplettsicherung\Ablage\BlockQuelle;
use OCA\Komplettsicherung\Command\Wiederherstellen;
use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Rueckholung\Ganz\Auftraege;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCA\Komplettsicherung\Rueckholung\Ganz\StandQuelle;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;
use OCA\Komplettsicherung\Tests\Echt\TestStaende;

define('OC_CONSOLE', 1);
[, $web, $ordner, $was] = $argv;
chdir($web);
require $web . '/lib/base.php';
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('komplettsicherung');
require __DIR__ . '/TestAblage.php';
require __DIR__ . '/TestStaende.php';

$ablage = new TestAblage($ordner);
$staende = new TestStaende($ordner, $ablage);
$app = \OCP\Server::get(\OCA\Komplettsicherung\AppInfo\Application::class)->getContainer();
$dienste = $app->get(\Psr\Container\ContainerInterface::class);
$dienste->registerService(BlockQuelle::class, static fn () => $ablage);
$dienste->registerService(StandQuelle::class, static fn () => $staende);
$start = microtime(true);
$ende = static function (string $text) use ($start): void {
	printf("%s: %.1f s, Spitze %.0f MB\n", $text, microtime(true) - $start, memory_get_peak_usage(true) / 1048576);
};

if ($was === 'sichern') {
	$id = $staende->sichern(\OCP\Server::get(DatenbankSicherung::class), new Zeitbudget(null));
	$ende('Stand ' . $id);
	exit;
}
if ($was === 'auftrag') {
	$dienste->get(Auftraege::class)->anlegen($argv[4], in_array('--alle-abmelden', $argv, true));
	echo json_encode($dienste->get(Auftraege::class)->lage()) . "\n";
	exit;
}
if ($was === 'cron') {
	register_shutdown_function(static fn () => $ende('cron'));
	$argv = ['cron.php'];
	require $web . '/cron.php';
	exit;
}

$rueck = $dienste->get(GanzRueckholung::class);
$befehl = $dienste->get(Wiederherstellen::class);
$konsole = new \Symfony\Component\Console\Application();
$konsole->setAutoExit(false);
$konsole->add($befehl);
$toeten = explode(':', (string)getenv('TOETEN') . ':1');
if ($toeten[0] !== '') {
	// Der Befehl meldet Schritte über beobachten(); hier wird sein Beobachter eingepackt
	$n = 0;
	$merkmal = new ReflectionProperty(GanzRueckholung::class, 'melden');
	$befehl->setCode(static function ($ein, $aus) use ($rueck, $merkmal, $toeten, &$n): int {
		$rueck->beobachten(static function (string $schritt) use ($toeten, &$n): void {
			if ($schritt === $toeten[0] && ++$n === (int)$toeten[1]) {
				if (getenv('WERFEN') !== false) {
					throw new RuntimeException("Fehler bei $schritt");
				}
				echo "kill -9 bei $schritt\n";
				posix_kill(getmypid(), SIGKILL);
			}
		});
		$stand = $ein->getArgument('stand');
		$ein->getOption('zurueck') ? $rueck->zurueck() : ($ein->getOption('fortsetzen') ? $rueck->fortsetzen() : $rueck->starten($stand, $ein->getOption('alle-abmelden') === true));
		return 0;
	});
}
$code = $konsole->run(new \Symfony\Component\Console\Input\ArrayInput((static function (array $a): array {
	$ein = ['command' => 'komplettsicherung:wiederherstellen'];
	foreach ($a as $x) {
		$ein[str_starts_with($x, '--') ? $x : 'stand'] = str_starts_with($x, '--') ? true : $x;
	}
	return $ein;
})(array_slice($argv, 4))));
$ende('Ende ' . $code);
exit($code);
