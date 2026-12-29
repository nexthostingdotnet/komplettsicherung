<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\Smbclient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Schutz der Verbindung. Die Meldungen stammen von smbclient 4.19 gegen echte Server; der ganze Ablauf steht in tests/Integration/ziele.php. */
final class SmbclientTest extends TestCase {
	private const OHNE_VERSCHLUESSELUNG = "Encryption required and server doesn't support SMB3 encryption - failing connect\n";
	private const GAST = "NTLMSSP packet check failed due to short signature (0 bytes)!\nNTLMSSP NTLM2 packet check failed due to invalid signature!\n"
		. "gensec_spnego_client_negTokenTarg_start: failed to verify mechListMIC: NT_STATUS_ACCESS_DENIED\nsession setup failed: NT_STATUS_ACCESS_DENIED\n";
	private const UNBEKANNT = "\nInvalid option --client-protection=encrypt: unknown option\n\nUsage: smbclient [OPTIONS] service <password>\n";

	/** @return list<array{string, string, ?string}> */
	public static function stufen(): array {
		return [
			['verschluesselt', self::OHNE_VERSCHLUESSELUNG, 'signiert'],
			['verschluesselt', self::UNBEKANNT, 'alt_verschluesselt'],
			['alt_verschluesselt', self::OHNE_VERSCHLUESSELUNG, 'alt_signiert'],
			// Unter die Signatur geht es nie
			['signiert', self::OHNE_VERSCHLUESSELUNG, null],
			['alt_signiert', self::OHNE_VERSCHLUESSELUNG, null],
			['signiert', self::GAST, null],
			['verschluesselt', "session setup failed: NT_STATUS_LOGON_FAILURE\n", null],
			['verschluesselt', '', null],
		];
	}

	#[DataProvider('stufen')]
	public function testNaechsteStufe(string $schutz, string $meldungen, ?string $weiter): void {
		self::assertSame($weiter, Smbclient::naechsterSchutz($schutz, $meldungen));
	}

	public function testOhneSignatur(): void {
		self::assertTrue(Smbclient::ohneSignatur(self::GAST));
		self::assertTrue(Smbclient::ohneSignatur('SMB signing is mandatory and the selected protocol level (NT1) does not support it.'));
		// Ein falsches Passwort bleibt ein falsches Passwort
		self::assertFalse(Smbclient::ohneSignatur("session setup failed: NT_STATUS_LOGON_FAILURE\n"));
		self::assertFalse(Smbclient::ohneSignatur("NT_STATUS_ACCESS_DENIED listing \\x\n"));
	}
}
