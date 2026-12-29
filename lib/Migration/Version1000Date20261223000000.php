<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Tabellen des Kerns. Alles hier ist Zwischenstand oder aus dem Speicherziel wiederaufbaubar und fehlt deshalb absichtlich
 * in der Sicherung der Datenbank (ks_block und alles mit ks_lauf).
 *
 * @psalm-api
 */
class Version1000Date20261223000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		// Welcher Block liegt wo. marke = Aufräum-Epoche, in der er zuletzt als gebraucht gesehen wurde
		if (!$schema->hasTable('ks_block')) {
			$t = $schema->createTable('ks_block');
			$t->addColumn('id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 1]);
			$t->addColumn('pack', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('ab', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('laenge', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('marke', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['pack', 'marke'], 'ks_block_pm');
		}

		if (!$schema->hasTable('ks_lauf_pack')) {
			$t = $schema->createTable('ks_lauf_pack');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('groesse', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('nr', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('zustand', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('im_index', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('vorgemerkt', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gesehen', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('geprueft', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['name'], 'ks_pack_name');
			$t->addIndex(['nr'], 'ks_pack_nr');
			$t->addIndex(['geprueft'], 'ks_pack_gepr');
		}

		if (!$schema->hasTable('ks_lauf_index')) {
			$t = $schema->createTable('ks_lauf_index');
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('zustand', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['name']);
		}

		if (!$schema->hasTable('ks_lauf')) {
			$t = $schema->createTable('ks_lauf');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('aufgabe', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('ausloeser', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('zustand', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('begonnen', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('geaendert', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('beendet', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('naechster', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('versuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('abstuerze', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('abbruch', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('fehler', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('stand_name', Types::STRING, ['notnull' => false, 'length' => 96]);
			$t->addColumn('stand_weg', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('daten', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ergebnis', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['zustand'], 'ks_lauf_zust');
		}

		// Lücken und Hinweise des laufenden Laufs. Pfade stehen base64-kodiert, weil Dateinamen kein UTF-8 sein müssen
		if (!$schema->hasTable('ks_lauf_luecke')) {
			$t = $schema->createTable('ks_lauf_luecke');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('lauf', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('pfad', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['lauf', 'hash'], 'ks_lueck_h');
		}

		// Dateien, die sich beim Lesen verändert haben
		if (!$schema->hasTable('ks_lauf_nach')) {
			$t = $schema->createTable('ks_lauf_nach');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('lauf', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('wurzel', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('pfad', Types::TEXT, ['notnull' => true]);
			$t->addColumn('zustand', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('eintrag', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['lauf', 'hash'], 'ks_nach_h');
		}

		if (!$schema->hasTable('ks_lauf_miete')) {
			$t = $schema->createTable('ks_lauf_miete');
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('marke', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '']);
			$t->addColumn('rechner', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => '']);
			$t->addColumn('ablauf', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['name']);
		}

		return $schema;
	}
}
