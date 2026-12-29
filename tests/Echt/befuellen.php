<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Füllt eine Test-Nextcloud über deren eigene Schnittstellen: Nutzer, Gruppen, Dateien, Freigaben, Kalender, Kontakte.
 *   php befuellen.php <web-ordner> <datei mit dem passwort der testnutzer>
 */

use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

define('OC_CONSOLE', 1);
[, $web, $pwDatei] = $argv;
require $web . '/lib/base.php';
$apps = Server::get(\OCP\App\IAppManager::class);
foreach (['files', 'files_sharing', 'files_versions', 'files_trashbin', 'dav'] as $a) {
	$apps->loadApp($a);
}
$pw = trim((string)file_get_contents($pwDatei));
$gruppe = Server::get(IGroupManager::class)->createGroup('Büro & Söhne 😀');
$namen = ['aenne' => 'Änne Müller-Lüdenscheidt 😀', 'boris' => 'Борис "B." O\'Neil', 'chloe' => '陳小明 \\ <b>'];
foreach ($namen as $uid => $anzeige) {
	$u = Server::get(IUserManager::class)->createUser($uid, $pw);
	$u->setDisplayName($anzeige);
	$gruppe->addUser($u);
	$heim = Server::get(IRootFolder::class)->getUserFolder($uid);
	$o = $heim->newFolder('Größe & Maß 😀')->newFolder('tief')->newFolder('tiefer');
	$o->newFile("Übersicht 'neu' 100%.txt", "Grüße aus Köln 😀\n" . str_repeat("Zeile\n", 100));
	$o->newFile('leer.txt', '');
	$o->newFile('binär.bin', random_bytes(6 * 1024 * 1024 + 17));
	for ($i = 0; $i < 50; $i++) {
		$heim->newFile("Notiz $i.md", "# Notiz $i\n" . bin2hex(random_bytes(200)));
	}
	$heim->get('Notiz 1.md')->putContent('zweite Fassung');
	$heim->get('Notiz 2.md')->delete();
}
$freigaben = Server::get(IManager::class);
foreach ([[IShare::TYPE_USER, 'boris'], [IShare::TYPE_GROUP, 'Büro & Söhne 😀'], [IShare::TYPE_LINK, null]] as $i => [$art, $mit]) {
	$s = $freigaben->newShare()->setNode(Server::get(IRootFolder::class)->getUserFolder('aenne')->get('Notiz ' . (10 + $i) . '.md'))
		->setShareType($art)->setSharedBy('aenne')->setPermissions(1);
	if ($mit !== null) {
		$s->setSharedWith($mit);
	} else {
		$s->setPassword('Geheim-' . $pw);
	}
	$freigaben->createShare($s);
}
$kalender = Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
$id = $kalender->createCalendar('principals/users/aenne', 'arbeit', ['{DAV:}displayname' => 'Arbeit 😀']);
for ($i = 0; $i < 20; $i++) {
	$z = sprintf('%02d', $i);
	$kalender->createCalendarObject($id, "termin-$i.ics", "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//DE\r\nBEGIN:VEVENT\r\nUID:termin-$i\r\nDTSTAMP:20261201T100000Z\r\nDTSTART:20261224T1000$z" . "Z\r\nSUMMARY:Größe 😀 $i\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
}
$kontakte = Server::get(\OCA\DAV\CardDAV\CardDavBackend::class);
$id = $kontakte->createAddressBook('principals/users/aenne', 'kunden', ['{DAV:}displayname' => 'Kunden']);
for ($i = 0; $i < 20; $i++) {
	$kontakte->createCard($id, "k$i.vcf", "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:k$i\r\nFN:Jürgen Weiß $i 😀\r\nPHOTO;ENCODING=b;TYPE=JPEG:" . base64_encode(random_bytes(3000)) . "\r\nEND:VCARD\r\n");
}
$conf = Server::get(\OCP\IAppConfig::class);
$conf->setValueString('kstest', 'geheim', 'streng-vertraulich-ü', false, true);
$conf->setValueString('komplettsicherung', 'probe_sicherung', 'aus der Sicherung', true);
echo "befüllt\n";
