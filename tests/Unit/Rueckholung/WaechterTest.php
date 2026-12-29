<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigDatei;
use OCA\Komplettsicherung\Rueckholung\Ganz\Protokoll;
use OCA\Komplettsicherung\Rueckholung\Ganz\Umschalter;
use OCA\Komplettsicherung\Tests\Ordner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** Mit echten Prozessen: Wird die Rückholung in der Vorbereitung abgeschossen, kommt die Nextcloud von selbst wieder. */
#[RequiresPhpExtension('posix')]
final class WaechterTest extends TestCase {
	use Ordner { tearDown as ordnerWeg; }

	private string $wurzel = '';
	/** @var resource|null */
	private $kind = null;

	protected function setUp(): void {
		$o = $this->ordner();
		$this->wurzel = $o . '/web';
		foreach (['/web/lib/composer', '/web/3rdparty', '/web/config', '/daten'] as $n) {
			mkdir($o . $n, 0700, true);
		}
		// So viel Nextcloud, wie rettung.php für den Wächter braucht
		file_put_contents($this->wurzel . '/3rdparty/autoload.php', '<?php namespace Psr\Container; interface ContainerInterface {}');
		file_put_contents($this->wurzel . '/lib/composer/autoload.php', '<?php namespace OC;
			class Config { public function __construct(public string $ordner) {} }
			class SystemConfig { public function __construct(private Config $c) {}
				public function getValue(string $k, mixed $sonst = null): mixed { $CONFIG = []; include $this->c->ordner . "config.php"; return $CONFIG[$k] ?? $sonst; } }');
		file_put_contents($this->wurzel . '/config/config.php', KonfigDatei::text(['datadirectory' => $o . '/daten', 'maintenance' => false]));
	}

	protected function tearDown(): void {
		if ($this->kind !== null) {
			proc_terminate($this->kind, 9);
			proc_close($this->kind);
		}
		$this->ordnerWeg();
	}

	/** @return int PID eines Prozesses, der wie die Rückholung in der Vorbereitung steht */
	private function vorbereiten(string $danach): int {
		$text = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
			use OCA\Komplettsicherung\Rueckholung\Ganz\{KonfigDatei, Protokoll, Waechter};
			$p = new Protokoll(' . var_export(dirname($this->wurzel) . '/daten', true) . ');
			$p->sperren();
			$p->anfangen(["zustand" => "vorbereiten"]);
			$w = new Waechter($p);
			$w->aufstellen(' . var_export($this->wurzel, true) . ');
			$k = new KonfigDatei(' . var_export($this->wurzel . '/config', true) . ');
			$k->wartung(true);
			' . $danach;
		$rohre = [];
		$this->kind = proc_open([PHP_BINARY, '-r', $text], [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $rohre) ?: null;
		self::assertNotNull($this->kind);
		self::assertSame("da\n", fgets($rohre[1]));
		return proc_get_status($this->kind)['pid'];
	}

	private function wartungAusBinnen(float $sekunden): bool {
		$k = new KonfigDatei($this->wurzel . '/config');
		for ($i = 0; $i < $sekunden * 20; $i++) {
			if ($k->lesen()['maintenance'] === false) {
				return true;
			}
			usleep(50000);
		}
		return false;
	}

	/** @return iterable<string, array{int}> */
	public static function signale(): iterable {
		yield 'kill -9' => [9];
		yield 'Strg+C' => [2];
		yield 'Verbindung weg' => [1];
	}

	#[DataProvider('signale')]
	public function testAbgeschossen(int $signal): void {
		$pid = $this->vorbereiten('echo "da\n"; sleep(60);');
		self::assertFalse($this->wartungAusBinnen(1), 'solange er lebt, bleibt der Wartungsmodus an');
		posix_kill($pid, $signal);
		self::assertTrue($this->wartungAusBinnen(10));
		$p = new Protokoll(dirname($this->wurzel) . '/daten');
		$p->laden();
		self::assertSame(Umschalter::VORBEREITEN, $p->text('zustand'), 'Fortsetzen und Zurücknehmen gehen weiter');
	}

	public function testNachDerVorbereitungFasstErNichtsMehrAn(): void {
		$this->vorbereiten('$p->merken(["zustand" => "umschalten"]); $w->entlassen(); echo "da\n"; sleep(1);');
		self::assertFalse($this->wartungAusBinnen(2));
	}
}
