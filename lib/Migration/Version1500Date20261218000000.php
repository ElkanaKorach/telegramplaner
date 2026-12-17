<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 1.5: Zugänge für Agenten (Programme, die über die Schnittstelle arbeiten) und ihr Protokoll.
 */
class Version1500Date20261218000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('tgp_agent_keys')) {
			$t = $schema->createTable('tgp_agent_keys');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 100]);
			// öffentlicher Teil des Schlüssels zum Nachschlagen; das Geheimnis wird nur als SHA-256 gespeichert
			$t->addColumn('key_id', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('secret_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('scopes', Types::TEXT, ['notnull' => false]);
			$t->addColumn('channel_ids', Types::TEXT, ['notnull' => false]);
			$t->addColumn('ip_allow', Types::TEXT, ['notnull' => false]);
			$t->addColumn('media_folder', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('rate_limit', Types::INTEGER, ['notnull' => true, 'default' => 30]);
			$t->addColumn('daily_limit', Types::INTEGER, ['notnull' => true, 'default' => 50]);
			$t->addColumn('enabled', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('expires_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_used_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('last_ip', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['key_id'], 'tgp_ak_keyid');
			$t->addIndex(['user_id'], 'tgp_ak_user');
		}

		if (!$schema->hasTable('tgp_agent_log')) {
			$t = $schema->createTable('tgp_agent_log');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('agent_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('method', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 40]);
			$t->addColumn('status', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('ip', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('detail', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['agent_id', 'at'], 'tgp_al_agent_at');
			$t->addIndex(['at'], 'tgp_al_at');
		}

		return $schema;
	}
}
