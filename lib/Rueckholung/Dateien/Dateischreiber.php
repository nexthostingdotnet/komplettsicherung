<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Rueckholung\Dateien;

use OCA\Komplettsicherung\Ablage\AblageZugang;
use OCA\Komplettsicherung\Ablage\BlockSenke;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;

/**
 * Spart beim Zurückholen vieler Dateien Zeit, ohne an der Dateiverwaltung vorbeizuschreiben.
 *
 * Nextcloud braucht für eine neue Datei rund 70 Datenbankschritte. Jeder schreibende ist sonst eine eigene Transaktion, die auf die Platte
 * wartet, bei SQLite macht das neun Zehntel der Zeit aus.
 */
class Dateischreiber {
	/** Größere Dateien nicht: Solange die Transaktion offen ist, warten bei SQLite alle anderen, und dort zählen die Datenbankschritte kaum */
	public const KLEIN = BlockSenke::HOECHSTENS;

	public function __construct(
		private IDBConnection $db,
		private AblageZugang $zugang,
	) {
	}

	/**
	 * Neue kleine Datei mit allem, was Nextcloud dazu einträgt, in einer Transaktion anlegen.
	 *
	 * @return bool false = nichts geschrieben, bitte ohne Transaktion versuchen
	 */
	public function anlegen(Folder $heim, string $pfad, string $inhalt, int $mtime): bool {
		if ($this->db->inTransaction()) {
			return false;
		}
		$this->db->beginTransaction();
		try {
			$datei = $heim->newFile($pfad, $inhalt);
			$gut = $datei->getSize() === strlen($inhalt);
			if ($gut) {
				$datei->touch($mtime);
				$this->db->commit();
				return true;
			}
		} catch (\Exception) {
			// Kontingent, Rechte, Verklemmung mit einem anderen Prozess: Der gewöhnliche Weg klärt es
		}
		if ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
		// Der Eintrag im Dateicache ist damit weg, die Datei selbst noch nicht
		try {
			if (!$heim->nodeExists($pfad)) {
				$heim->getStorage()->unlink($heim->getInternalPath() . '/' . $pfad);
			}
		} catch (\Exception) {
			// Der nächste Versuch überschreibt sie
		}
		return false;
	}

	/**
	 * Hat die Datei schon genau diesen Inhalt? Dann braucht es weder Überschreiben noch eine weitere Version. Verglichen wird der ganze
	 * Inhalt über die Kennungen der Blöcke, ohne etwas herunterzuladen.
	 *
	 * @param iterable<string> $bloecke
	 */
	public function gleich(File $datei, int $groesse, iterable $bloecke): bool {
		try {
			if ($datei->getSize() !== $groesse) {
				return false;
			}
			// Nur lesen, ohne Sperren: Die lägen sonst wieder je Datei als Dutzend Schreibvorgänge in der Datenbank
			$h = $datei->getStorage()->fopen($datei->getInternalPath(), 'r');
			if (!is_resource($h)) {
				return false;
			}
			try {
				$krypto = $this->zugang->ablage()->krypto;
				$gelesen = 0;
				foreach ($bloecke as $id) {
					$t = stream_get_contents($h, BlockSenke::HOECHSTENS);
					if ($t === false || $t === '' || $krypto->id('d', $t) !== $id) {
						return false;
					}
					$gelesen += strlen($t);
				}
				return $gelesen === $groesse;
			} finally {
				fclose($h);
			}
		} catch (\Exception) {
			return false;
		}
	}
}
