<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\AppInfo;

use OCA\Komplettsicherung\AppInfo\Application;
use OCA\Komplettsicherung\Migration\HintergrundJobsEntfernen;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class InfoXmlTest extends TestCase {
	private \SimpleXMLElement $info;

	protected function setUp(): void {
		$xml = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($xml);
		$this->info = $xml;
	}

	public function testIdUndNamespacePassenZurKlasse(): void {
		$this->assertSame(Application::APP_ID, (string)$this->info->id);
		$this->assertSame('Komplettsicherung', (string)$this->info->namespace);
	}

	public function testZielversionen(): void {
		$nc = $this->info->dependencies->nextcloud;
		$this->assertSame('34', (string)$nc['min-version']);
		$this->assertSame('35', (string)$nc['max-version']);
		$this->assertSame('8.2', (string)$this->info->dependencies->php['min-version']);
	}

	public function testVersionGleichPackageJson(): void {
		$pkg = json_decode((string)file_get_contents(__DIR__ . '/../../../package.json'), true);
		$this->assertSame((string)$this->info->version, $pkg['version']);
	}

	public function testKeinNextcloudImNamen(): void {
		$this->assertStringNotContainsStringIgnoringCase('nextcloud', (string)$this->info->name);
	}

	public function testOhneLizenzpaket(): void {
		$this->assertDirectoryDoesNotExist(__DIR__ . '/../../../lib/Lizenz');
	}

	/** Ein neuer Auftrag in info.xml muss beim Entfernen der App auch verschwinden */
	public function testEntfernenNimmtAlleAuftraegeHeraus(): void {
		$this->assertSame([HintergrundJobsEntfernen::class], array_map(strval(...), iterator_to_array($this->info->{'repair-steps'}->uninstall->step, false)));
		$jobs = array_map(strval(...), iterator_to_array($this->info->{'background-jobs'}->job, false));
		$this->assertNotSame([], $jobs);
		$entfernt = [];
		$liste = $this->createMock(IJobList::class);
		$liste->method('remove')->willReturnCallback(function (string $klasse) use (&$entfernt): void {
			$entfernt[] = $klasse;
		});
		(new HintergrundJobsEntfernen($liste))->run($this->createMock(IOutput::class));
		$this->assertSame([], array_diff($jobs, $entfernt));
	}
}
