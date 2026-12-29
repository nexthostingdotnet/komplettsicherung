<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Füllt eine Testinstanz mit Nutzern und Dateien wie im echten Leben und verändert sie Tag für Tag, alles über Nextcloud selbst (als Nutzer nc):
 *   php leben.php <instanz> anfang <mb>     Nutzer, Gruppe, Ordner, sperrige Dateinamen, Freigaben, App-Einstellungen, Kalender, Kontakte,
 *                                           Schlagwörter, Kommentare, Bilder mit Vorschau, eigene Tabelle
 *   php leben.php <instanz> tabellen        nur die eigenen Tabellen
 *   php leben.php <instanz> tag <n> <mb>    neue, geänderte, umbenannte, verschobene und gelöschte Dateien, ungefähr so viele MB
 *   php leben.php <instanz> pruefen         Nutzer, Freigaben, Schlagwörter, Kommentare, Einstellungen und Kalender als JSON, zum Vergleich nach dem Zurückholen
 */

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\Share\IShare;

[, $instanz, $was] = $argv;
if (preg_match('/\Aksg[1-4]\z/', $instanz) !== 1) {
	exit("nur ksg1 bis ksg4\n");
}
$K = '/srv/nc-dev/ksg';
$web = "/srv/nc/$instanz/web";
define('OC_CONSOLE', 1);
chdir($web);
require $web . '/lib/base.php';
$nutzer = ['aenne', 'boris', 'anna.log'];
$wurzel = Server::get(IRootFolder::class);
$teilen = Server::get(\OCP\Share\IManager::class);
$db = Server::get(\OCP\IDBConnection::class);

if ($was === 'pruefen') {
	$aus = ['nutzer' => [], 'freigaben' => [], 'kalender' => [], 'karten' => []];
	Server::get(\OCP\IUserManager::class)->callForAllUsers(function (\OCP\IUser $u) use (&$aus): void {
		$aus['nutzer'][$u->getUID()] = [$u->getDisplayName(), Server::get(\OCP\IGroupManager::class)->getUserGroupIds($u)];
	});
	$r = $db->executeQuery('SELECT share_type, share_with, uid_owner, file_target, permissions, token FROM *PREFIX*share ORDER BY id');
	while ($z = $r->fetch()) {
		$aus['freigaben'][] = array_map(strval(...), $z);
	}
	foreach (['kalender' => 'calendarobjects', 'karten' => 'cards'] as $k => $t) {
		$r = $db->executeQuery("SELECT * FROM *PREFIX*$t ORDER BY id");
		while ($z = $r->fetch()) {
			$d = $z[$k === 'karten' ? 'carddata' : 'calendardata'];
			$aus[$k][] = [$z['uri'], md5(is_resource($d) ? (string)stream_get_contents($d) : (string)$d)];
		}
	}
	foreach (['schlagwoerter' => 'SELECT t.name, f.path FROM *PREFIX*systemtag t JOIN *PREFIX*systemtag_object_mapping m ON m.systemtagid = t.id JOIN *PREFIX*filecache f ON f.fileid = '
		. ($db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_MYSQL ? 'm.objectid' : 'CAST(m.objectid AS BIGINT)') . " WHERE m.objecttype = 'files'",
		'kommentare' => "SELECT actor_id, message, object_id FROM *PREFIX*comments WHERE object_type = 'files'"] as $k => $sql) {
		$aus[$k] = array_map(static fn (array $z): string => implode(' | ', $z), $db->executeQuery($sql)->fetchAll());
		sort($aus[$k]);
	}
	$c = Server::get(\OCP\IAppConfig::class);
	$aus['einstellungen'] = [$c->getValueString('ksgtest', 'text'), $c->getValueInt('ksgtest', 'zahl'), $c->getValueString('ksgtest', 'geheim'), Server::get(\OCP\IConfig::class)->getUserValue('aenne', 'ksgtest', 'eigen')];
	echo json_encode($aus, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
	exit;
}

// Unter Dateiarbeit in der Konsole gehört das Anmelden: Papierkorb und Versionen richten sich danach
$als = static function (string $uid) use ($wurzel): Folder {
	$u = Server::get(\OCP\IUserManager::class)->get($uid);
	Server::get(\OCP\IUserSession::class)->setUser($u);
	\OC_Util::tearDownFS();
	\OC_Util::setupFS($uid);
	return $wurzel->getUserFolder($uid);
};
// Größen wie in echten Ablagen: viele kleine, wenige große. Ein Drittel lässt sich gut zusammendrücken
$inhalt = static function (?int $g = null): string {
	$g ??= (int)min(12e6, 40e3 * exp(1.8 * sqrt(-2 * log(max(1e-9, mt_rand() / mt_getrandmax()))) * cos(2 * M_PI * mt_rand() / mt_getrandmax())));
	return mt_rand(0, 2) === 0 ? str_pad('', $g, 'Zeile ' . bin2hex(random_bytes(8)) . "\n") : random_bytes(max(1, $g));
};

if ($was === 'anfang') {
	mt_srand(1);
	$um = Server::get(\OCP\IUserManager::class);
	$gm = Server::get(\OCP\IGroupManager::class);
	$gruppe = $gm->createGroup('Büro & Lager');
	$pw = json_decode((string)@file_get_contents("$K/not/nutzer-$instanz.json"), true) ?: [];
	foreach ($nutzer as $uid) {
		$pw[$uid] ??= bin2hex(random_bytes(12));
		$u = $um->get($uid) ?? $um->createUser($uid, $pw[$uid]);
		$u->setDisplayName("Ännchen „{$uid}“ O'Neil 😀");
		$gruppe->addUser($u);
	}
	touch("$K/not/nutzer-$instanz.json");
	chmod("$K/not/nutzer-$instanz.json", 0600);
	file_put_contents("$K/not/nutzer-$instanz.json", json_encode($pw));
	foreach ($nutzer as $i => $uid) {
		$heim = $als($uid);
		foreach ($heim->getDirectoryListing() as $n) {
			$n->delete();
		}
		$o = $heim->newFolder('Sperrig');
		foreach (['leer.txt' => '', 'Übergrößenträger ß.txt' => 'ä', '😀 日本語 العربية.txt' => 'x', ' Leerzeichen vorn.txt' => 'y', "Anführung ' und % $ ; &.txt" => 'z', str_repeat('n', 200) . '.txt' => 'lang',
			"a\u{0308} zerlegt.txt" => 'NFD', 'null.bin' => "\0\0\0\xff\xfe", 'genau 4 MiB.bin' => random_bytes(4194304), '4 MiB und 1.bin' => random_bytes(4194305), 'datei.part.txt' => 'part', '0' => 'Name null', 'uploads' => 'Datei namens uploads'] as $name => $x) {
			$o->newFile((string)$name, $x);
		}
		$t = $o;
		for ($k = 0; $k < 12; $k++) {
			$t = $t->newFolder("Ebene $k");
		}
		$t->newFile('tief.txt', 'ganz unten');
		$o->newFolder('leerer Ordner');
		if ($i === 0) {
			$heim->newFile('Film.bin', random_bytes(30_000_000));
		}
		for ($ist = 0; $ist < (int)$argv[3] * 1e6 / 3;) {
			$x = $inhalt();
			$ist += strlen($x);
			$name = 'Ordner ' . mt_rand(1, 25);
			$z = $heim->nodeExists($name) ? $heim->get($name) : $heim->newFolder($name);
			$z->newFile(bin2hex(random_bytes(6)) . '.dat', $x);
		}
	}
	$heim = $als('aenne');
	foreach ([[IShare::TYPE_USER, 'boris', 'Sperrig'], [IShare::TYPE_GROUP, 'Büro & Lager', 'Film.bin'], [IShare::TYPE_LINK, null, 'Sperrig/Übergrößenträger ß.txt']] as [$art, $mit, $pfad]) {
		$s = $teilen->newShare();
		$s->setNode($heim->get($pfad))->setShareType($art)->setSharedBy('aenne')->setPermissions($art === IShare::TYPE_LINK || $pfad === 'Film.bin' ? 1 : 31);
		if ($mit !== null) {
			$s->setSharedWith($mit);
		}
		$teilen->createShare($s);
	}
	$tags = Server::get(\OCP\SystemTag\ISystemTagManager::class);
	$zuordnung = Server::get(\OCP\SystemTag\ISystemTagObjectMapper::class);
	$sagen = Server::get(\OCP\Comments\ICommentsManager::class);
	$bilder = $heim->newFolder('Bilder 📷');
	foreach (['Übersicht 😀', 'Straße', 'Grün & Blau', 'Ende'] as $n => $name) {
		$b = imagecreatetruecolor(900 + $n, 600);
		for ($k = 0; $k < 200; $k++) {
			imagefilledellipse($b, mt_rand(0, 900), mt_rand(0, 600), mt_rand(5, 150), mt_rand(5, 150), mt_rand(0, 0xffffff));
		}
		ob_start();
		$n % 2 === 0 ? imagepng($b) : imagejpeg($b);
		$f = $bilder->newFile($name . ($n % 2 === 0 ? '.png' : '.jpg'), (string)ob_get_clean());
		foreach ([[64, 64], [256, 256], [512, 512]] as [$x, $y]) {
			Server::get(\OCP\IPreview::class)->getPreview($f, $x, $y);
		}
		$zuordnung->assignTags((string)$f->getId(), 'files', [$tags->createTag(['Geprüft ✅', 'wichtig', 'Größe "XL"', '2026'][$n], true, true)->getId()]);
		$k = $sagen->create('users', 'aenne', 'files', (string)$f->getId());
		$k->setMessage("Kommentar $n zu „{$name}“\nzweite Zeile 👍")->setVerb('comment');
		$sagen->save($k);
	}
	$c = Server::get(\OCP\IAppConfig::class);
	$c->setValueString('ksgtest', 'text', "Grüße\nmit Umbruch 'und' \\ Strich 😀");
	$c->setValueInt('ksgtest', 'zahl', 4242);
	$c->setValueString('ksgtest', 'geheim', 'streng geheim', sensitive: true);
	Server::get(\OCP\IConfig::class)->setUserValue('aenne', 'ksgtest', 'eigen', 'wért');
	$cal = Server::get(\OCA\DAV\CalDAV\CalDavBackend::class);
	$kid = $cal->createCalendar('principals/users/aenne', 'ksg', ['{DAV:}displayname' => 'Prüfkalender']);
	$card = Server::get(\OCA\DAV\CardDAV\CardDavBackend::class);
	$bid = $card->createAddressBook('principals/users/aenne', 'ksg', ['{DAV:}displayname' => 'Prüfbuch']);
	for ($k = 0; $k < 300; $k++) {
		$cal->createCalendarObject($kid, "t$k.ics", "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ksg//DE\r\nBEGIN:VEVENT\r\nUID:ksg-$k\r\nDTSTAMP:20261201T080000Z\r\nDTSTART:20261224T" . sprintf('%02d', $k % 24) . "0000Z\r\nSUMMARY:Termin $k äöü 😀\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$card->createCard($bid, "k$k.vcf", "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:ksg-$k\r\nFN:Mensch $k Müller\r\nNOTE:" . str_repeat('ß', $k) . "\r\nEND:VCARD\r\n");
	}
}

if ($was === 'anfang' || $was === 'tabellen') {
	// Alle Arten von Spalten, die Nextcloud kennt, mit Grenzwerten
	$conn = Server::get(\OC\DB\Connection::class);
	$schema = new \OC\DB\SchemaWrapper($conn);
	if (!$schema->hasTable('ksg_arten')) {
		$t = $schema->createTable('ksg_arten');
		$t->addColumn('id', 'bigint', ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		foreach (['gross' => 'bigint', 'klein' => 'smallint', 'ja' => 'boolean', 'komma' => 'float', 'genau' => 'decimal', 'wort' => 'string', 'text' => 'text', 'roh' => 'blob', 'zeit' => 'datetime', 'daten' => 'json'] as $n => $a) {
			$t->addColumn($n, $a, ['notnull' => false] + match ($a) {
				'string' => ['length' => 200], 'decimal' => ['precision' => 20, 'scale' => 6], default => []
			});
		}
		$t->setPrimaryKey(['id']);
		$t->addIndex(['wort'], 'ksg_arten_wort');
		$t->addUniqueIndex(['gross', 'klein'], 'ksg_arten_eins');
		$ohne = $schema->createTable('ksg_ohne');
		$ohne->addColumn('a', 'string', ['length' => 64, 'notnull' => false]);
		$ohne->addColumn('b', 'integer', ['notnull' => false]);
		$conn->migrateToSchema($schema->getWrappedSchema());
	}
	foreach ([[PHP_INT_MAX, 32767, true, 1.5, '12345678901234.123456', 'äöü 😀 \'"\\', "Zeile\nzwei\t\\N", random_bytes(3000), '2026-12-24 18:00:00', '{"a":[1,2.5,null]}'], [PHP_INT_MIN, -32768, false, -1e-9, '-0.000001', '', '', '', '1970-01-01 00:00:01', '[]'],
		[0, 0, false, 0.1, '0', ' ', str_repeat('lang ', 40000), "\0\\'\xff", '2038-01-20 00:00:00', '"x"'], [null, null, null, null, null, null, null, null, null, null], [7, 7, true, 3.14159265358979, '7', 'NULL', 'NULL', 'NULL', '2026-03-29 02:30:00', 'null']] as $z) {
		$q = $db->getQueryBuilder();
		$q->insert('ksg_arten');
		foreach (['gross' => 1, 'klein' => 1, 'ja' => \PDO::PARAM_BOOL, 'komma' => 2, 'genau' => 2, 'wort' => 2, 'text' => 2, 'roh' => 3, 'zeit' => 2, 'daten' => 2] as $n => $a) {
			$w = array_shift($z);
			$q->setValue($n, $q->createNamedParameter($w, $w === null ? \PDO::PARAM_NULL : $a));
		}
		$q->executeStatement();
	}
	for ($k = 0; $k < 2500; $k++) {
		$db->executeStatement('INSERT INTO *PREFIX*ksg_ohne (a, b) VALUES (?, ?)', [$k % 7 === 0 ? null : 'Wert ' . intdiv($k, 2), intdiv($k, 2)]);
	}
	echo "angelegt\n";
	exit;
}

if ($was === 'tag') {
	$tag = (int)$argv[3];
	mt_srand(1000 + $tag);
	$z = ['neu' => 0, 'geaendert' => 0, 'weg' => 0, 'umbenannt' => 0, 'verschoben' => 0];
	foreach ($nutzer as $uid) {
		$heim = $als($uid);
		$ordner = array_values(array_filter($heim->getDirectoryListing(), static fn ($n): bool => $n instanceof Folder && str_starts_with($n->getName(), 'Ordner ')));
		$alle = [];
		foreach ($ordner as $o) {
			foreach ($o->getDirectoryListing() as $n) {
				if ($n instanceof File) {
					$alle[] = $n;
				}
			}
		}
		for ($ist = 0; $ist < (float)$argv[4] * 1e6 / 3 && $alle !== [];) {
			$wurf = mt_rand(0, 99);
			$k = array_rand($alle);
			$f = $alle[$k];
			if ($wurf < 35) {
				$x = $inhalt();
				$alle[] = $ordner[array_rand($ordner)]->newFile(bin2hex(random_bytes(6)) . '.dat', $x);
				$ist += strlen($x);
				$z['neu']++;
			} elseif ($wurf < 60) {
				$x = $inhalt();
				$f->putContent($x);
				$ist += strlen($x);
				$z['geaendert']++;
			} elseif ($wurf < 90) {
				$ist += $f->getSize();
				$f->delete();
				unset($alle[$k]);
				$z['weg']++;
			} else {
				$alle[$k] = $f->move(($wurf < 95 ? $f->getParent() : $ordner[array_rand($ordner)])->getPath() . '/' . bin2hex(random_bytes(6)) . ' neu.dat');
				$z[$wurf < 95 ? 'umbenannt' : 'verschoben']++;
			}
		}
		if ($tag % 9 === 0 && $ordner !== []) {
			$ordner[0]->move($heim->getPath() . '/Ordner ' . (100 + $tag));
		}
	}
	// Mit zurückgestellter Uhr (uhr.php) lägen eben angelegte Aufträge in der Zukunft, und cron finge keinen an
	$db->executeStatement('UPDATE *PREFIX*jobs SET last_checked = 0, last_run = 0 WHERE last_checked > ?', [time() + (int)@file_get_contents("$K/not/uhr-$instanz")]);
	echo json_encode($z), "\n";
}
