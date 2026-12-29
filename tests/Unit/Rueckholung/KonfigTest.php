<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigDatei;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigLeser;
use OCA\Komplettsicherung\Rueckholung\Ganz\KonfigMischer;
use OCA\Komplettsicherung\Tests\Ordner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KonfigTest extends TestCase {
	use Ordner;

	private const KERN = ['secret' => 'geheim-alt', 'passwordsalt' => 'salz-alt', 'instanceid' => 'ocalt'];

	public function testLiestOhneAuszufuehren(): void {
		$marke = $this->ordner() . '/ausgefuehrt';
		$l = new KonfigLeser();
		$k = $l->lesen("<?php\n// Kommentar\n\$CONFIG = array (\n 'a' => 'x\\'y', 'n' => -5, 'w' => true, 'l' => ['p', 'q' => 1.5,], 'z' => null,\n"
			. " 'boese' => file_put_contents('$marke', 'x'), 'umgebung' => getenv('HOME'), 'danach' => 'da',\n);\n");
		self::assertFileDoesNotExist($marke);
		self::assertSame(['a' => "x'y", 'n' => -5, 'w' => true, 'l' => ['p', 'q' => 1.5], 'z' => null, 'danach' => 'da'], $k);
		self::assertSame(['boese', 'umgebung'], $l->ausgelassen());
	}

	/** @return iterable<string, array{string}> */
	public static function unlesbar(): iterable {
		yield 'leer' => [''];
		yield 'kein PHP' => ['hallo'];
		yield 'kein CONFIG' => ['<?php $x = 1;'];
		yield 'Aufruf statt Liste' => ['<?php $CONFIG = system("id");'];
		yield 'offen' => ['<?php $CONFIG = [\'a\' => \'b\''];
	}

	#[DataProvider('unlesbar')]
	public function testUnlesbares(string $php): void {
		$this->expectException(GanzFehler::class);
		(new KonfigLeser())->lesen($php);
	}

	public function testMischen(): void {
		$m = (new KonfigMischer())->mischen(
			self::KERN + ['dbpassword' => 'alt', 'dbhost' => 'alt', 'datadirectory' => '/alt', 'trusted_domains' => ['alt'], 'overwrite.cli.url' => 'alt', 'redis' => ['host' => 'alt'],
				'mail_smtphost' => 'mail', 'default_language' => 'de', 'version' => '1.0', 'maintenance' => false, 'preview_ffmpeg_path' => '/gibt/es/nicht', "schlecht\n" => 1],
			['secret' => 'neu', 'passwordsalt' => 'neu', 'instanceid' => 'ocneu', 'dbpassword' => 'neu', 'dbhost' => 'neu', 'datadirectory' => '/neu', 'trusted_domains' => ['neu'], 'nur_hier' => 1],
			[], '35.0.1.2');
		$k = $m['konfig'];
		self::assertSame(self::KERN, array_intersect_key($k, self::KERN));
		self::assertSame(['neu', 'neu', '/neu', ['neu'], 'mail', 'de'], [$k['dbpassword'], $k['dbhost'], $k['datadirectory'], $k['trusted_domains'], $k['mail_smtphost'], $k['default_language']]);
		self::assertArrayNotHasKey('overwrite.cli.url', $k);
		self::assertArrayNotHasKey('redis', $k);
		self::assertArrayNotHasKey('nur_hier', $k);
		self::assertSame(['35.0.1.2', true, true], [$k['version'], $k['installed'], $k['maintenance']]);
		self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $k['data-fingerprint']);
		self::assertCount(2, $m['ausgelassen']);
	}

	public function testVorgabeDesServersWiderspricht(): void {
		$this->expectExceptionMessage(GanzFehler::KONFIG_FEST);
		(new KonfigMischer())->mischen(self::KERN, self::KERN, ['secret' => 'fest'], '35.0.1.2');
	}

	public function testOhneGeheimnis(): void {
		$this->expectExceptionMessage(GanzFehler::KONFIG_INHALT);
		(new KonfigMischer())->mischen(['secret' => ''] + self::KERN, self::KERN, [], '35.0.1.2');
	}

	public function testDatei(): void {
		$o = $this->ordner();
		$d = new KonfigDatei($o);
		file_put_contents($o . '/config.php', KonfigDatei::text(['a' => "'; system('id'); //", 'maintenance' => false]));
		chmod($o . '/config.php', 0640);
		$d->wartung(true);
		self::assertSame(['a' => "'; system('id'); //", 'maintenance' => true], $d->lesen());
		self::assertSame(0640, fileperms($o . '/config.php') & 0777);
		self::assertSame(['config.php'], array_values(array_diff(scandir($o), ['.', '..'])));
		file_put_contents($o . '/a.config.php', '<?php $CONFIG = ["b" => 2];');
		self::assertSame(2, $d->vorgaben()['b']);
	}
}
