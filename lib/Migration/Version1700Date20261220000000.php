<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 1.7: Abonnentenzahlen, Reaktionen, Klicks auf Knöpfe und Neumond-Sichtungen.
 */
class Version1700Date20261220000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Abonnenten je Kanal und Tag
		if (!$schema->hasTable('tgp_members')) {
			$t = $schema->createTable('tgp_members');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('day', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('members', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['channel_id', 'day'], 'tgp_mem_ch_day');
		}

		// Reaktionen je gesendeter Nachricht (nur Anzahlen je Emoji, keine Personen)
		if (!$schema->hasTable('tgp_reactions')) {
			$t = $schema->createTable('tgp_reactions');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('message_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('counts', Types::TEXT, ['notnull' => false]);
			$t->addColumn('total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['channel_id', 'message_id'], 'tgp_react_msg');
		}

		// Knöpfe mit Klickzählung
		if (!$schema->hasTable('tgp_links')) {
			$t = $schema->createTable('tgp_links');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('token', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('url', Types::TEXT, ['notnull' => true]);
			$t->addColumn('label', Types::STRING, ['notnull' => false, 'length' => 100]);
			$t->addColumn('clicks', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['token'], 'tgp_links_token');
			$t->addIndex(['post_id'], 'tgp_links_post');
			$t->addIndex(['channel_id'], 'tgp_links_channel');
		}
		if (!$schema->hasTable('tgp_link_days')) {
			$t = $schema->createTable('tgp_link_days');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('link_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('day', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('clicks', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['link_id', 'day'], 'tgp_ld_link_day');
		}

		// Neumond-Sichtungen je Kanal und Neumond
		if (!$schema->hasTable('tgp_sightings')) {
			$t = $schema->createTable('tgp_sightings');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('conjunction', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('predicted_day', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);
			$t->addColumn('asked_day', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('asks', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('seen_day', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('month_no', Types::SMALLINT, ['notnull' => false]);
			$t->addColumn('confirmed_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('confirmed_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('messages', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['channel_id', 'conjunction'], 'tgp_sight_ch_conj');
			$t->addIndex(['channel_id', 'seen_day'], 'tgp_sight_seen');
		}

		// Verlauf: gesendete Posts eines Kanals nach Zeit (Auswertung, Feed)
		if ($schema->hasTable('tgp_log')) {
			$t = $schema->getTable('tgp_log');
			if (!$t->hasIndex('tgp_log_ch_sent')) {
				$t->addIndex(['channel_id', 'sent_at'], 'tgp_log_ch_sent');
			}
		}

		return $schema;
	}
}
