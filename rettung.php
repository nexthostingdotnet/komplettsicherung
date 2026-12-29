<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Rettung nach einer abgebrochenen Rückholung, wenn Nextcloud und occ nicht mehr starten. Nur über die Kommandozeile, als
 * der Nutzer, dem config.php gehört:
 *   php rettung.php --zurueck       alte Nextcloud wieder an ihren Platz
 *   php rettung.php --fortsetzen    Rückholung zu Ende bringen, egal wie weit sie war
 *   … --nextcloud=/pfad             wenn die App außerhalb des Nextcloud-Ordners liegt
 * --waechter ruft die Rückholung selbst auf (siehe Waechter).
 * Lädt nur Klassen für Konfiguration und Datenbankverbindung, keine Apps.
 */

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigDatei;
use OCA\Komplettsicherung\Rueckholung\Ganz\Laufsperre;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Rettung;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Rueckholung\Ganz\Waechter;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
$wahl = getopt('', ['zurueck', 'fortsetzen', 'waechter', 'nextcloud:']);
$wurzel = is_array($wahl) && is_string($wahl['nextcloud'] ?? null) ? rtrim($wahl['nextcloud'], '/') : dirname(__DIR__, 2);
if (!is_array($wahl) || count(array_intersect_key($wahl, ['zurueck' => 0, 'fortsetzen' => 0, 'waechter' => 0])) !== 1 || !is_file($wurzel . '/lib/composer/autoload.php')) {
	fwrite(STDERR, "Helps when a restore of the whole Nextcloud was interrupted and Nextcloud does not come back.\n\n"
		. "  php rettung.php --fortsetzen    continue the restore\n"
		. "  php rettung.php --zurueck       undo it and bring back the previous Nextcloud\n\n"
		. "If this app is not inside the Nextcloud folder, add --nextcloud=/path/to/nextcloud\n");
	exit(2);
}
$umgebung = getenv('NEXTCLOUD_CONFIG_DIR');
$ordner = $umgebung === false || $umgebung === '' ? $wurzel . '/config' : rtrim($umgebung, '/');
if (function_exists('posix_geteuid') && posix_geteuid() !== @fileowner($ordner . '/config.php')) {
	fwrite(STDERR, "Run this as the user that owns config/config.php.\n");
	exit(1);
}
require $wurzel . '/3rdparty/autoload.php';
require $wurzel . '/lib/composer/autoload.php';
/** Nextcloud liest den eigenen Ordner aus dieser Klasse; die echte aus lib/base.php startete alles, auch die Apps */
final class OC {
	public static string $SERVERROOT = '';
}
OC::$SERVERROOT = $wurzel;
spl_autoload_register(static function (string $klasse): void {
	$anfang = 'OCA\\Komplettsicherung\\';
	if (str_starts_with($klasse, $anfang)) {
		require __DIR__ . '/lib/' . str_replace('\\', '/', substr($klasse, strlen($anfang))) . '.php';
	}
});

$protokoll = null;
$auskunft = null;
try {
	$system = new \OC\SystemConfig(new \OC\Config($ordner . '/'));
	$protokoll = new Protokoll((string)realpath((string)$system->getValue('datadirectory', $wurzel . '/data')));
	if (isset($wahl['waechter'])) {
		(new Waechter($protokoll))->warten(new KonfigDatei($ordner));
		exit(0);
	}
	$dienste = new class($system) implements \Psr\Container\ContainerInterface {
		public function __construct(
			private \OC\SystemConfig $system,
		) {
		}
		#[\Override]
		public function get(string $id): object {
			return $this;
		}
		/** Einstellungen (TLS, Socket, Port) von Nextcloud, die Verbindung selbst ohne dessen Hülle: Die braucht den ganzen Server */
		public function getConnection(string $art, array $zusatz): object {
			// Den Zwischenspeicher braucht die Fabrik nur bei aufgeteilten Datenbanken, und die lehnt VerbindungFabrik ab
			$f = new \OC\DB\ConnectionFactory($this->system, (new ReflectionClass(\OC\Memcache\Factory::class))->newInstanceWithoutConstructor());
			$p = $f->createConnectionParams('', $zusatz, $art)['primary'];
			unset($p['wrapperClass'], $p['adapter']);
			if (isset($p['host'])) {
				$p['host'] = preg_replace('/^\[([^\]]+)\]$/', '$1', $p['host']);
			}
			$v = \Doctrine\DBAL\DriverManager::getConnection($p);
			return new class($v) {
				public function __construct(
					private \Doctrine\DBAL\Connection $v,
				) {
				}
				public function ensureConnectedToPrimary(): void {
				}
				public function getNativeConnection(): mixed {
					return $this->v->getNativeConnection();
				}
				public function close(): void {
					$this->v->close();
				}
			};
		}
		#[\Override]
		public function has(string $id): bool {
			return $id === 'OC\DB\ConnectionFactory';
		}
	};
	$protokoll->sperren();
	$laufsperre = new Laufsperre();
	$laufsperre->nehmen((string)realpath((string)$system->getValue('datadirectory', $wurzel . '/data')), (string)$system->getValue('instanceid', ''));
	$konfig = new KonfigDatei($ordner);
	$umschalter = new Umschalter(new VerbindungFabrik($dienste, new \OC\AllConfig($system)), $konfig, $protokoll,
		static function (string $schritt) use ($protokoll): void {
			$protokoll->merken(['schritt' => $schritt]);
			echo Rettung::schritt($schritt);
		}, static function (): void {
		});
	$rettung = new Rettung($protokoll, $konfig, $umschalter, $wurzel);
	$auskunft = isset($wahl['zurueck']) ? $rettung->zurueck() : $rettung->fortsetzen();
	fwrite($auskunft['ende'] === 0 ? STDOUT : STDERR, $auskunft['text'] . "\n");
} catch (GanzFehler|DatenbankFehler $e) {
	fwrite(STDERR, Rettung::fehler($e) . "\n");
	exit(1);
} finally {
	// Beide Sperren braucht gleich occ
	$protokoll?->freigeben();
	unset($laufsperre);
}
if ($auskunft['weiter']) {
	$rest = 'komplettsicherung:wiederherstellen --fortsetzen';
	$rohre = [];
	$p = function_exists('proc_open') ? @proc_open([PHP_BINARY, '-d', 'memory_limit=512M', $wurzel . '/occ', ...explode(' ', $rest)], [STDIN, STDOUT, STDERR], $rohre, $wurzel) : false;
	if (!is_resource($p)) {
		echo 'To continue, run: ' . $rettung->occ($rest) . "\n";
		exit(0);
	}
	exit(proc_close($p));
}
exit($auskunft['ende']);
