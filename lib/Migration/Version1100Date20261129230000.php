<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Teamarbeit: Kanäle teilen, Freigabe vor dem Senden, Standort je Kanal.
 */
class Version1100Date20261129230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('tgp_shares')) {
			$table = $schema->createTable('tgp_shares');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('share_type', Types::STRING, ['notnull' => true, 'length' => 8]);
			$table->addColumn('share_with', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'editor']);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['channel_id'], 'tgp_shares_channel');
			$table->addIndex(['share_type', 'share_with'], 'tgp_shares_with');
		}

		$channels = $schema->getTable('tgp_channels');
		if (!$channels->hasColumn('require_approval')) {
			$channels->addColumn('require_approval', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		if (!$channels->hasColumn('location_name')) {
			$channels->addColumn('location_name', Types::STRING, ['notnull' => false, 'length' => 120]);
			$channels->addColumn('latitude', Types::STRING, ['notnull' => false, 'length' => 16]);
			$channels->addColumn('longitude', Types::STRING, ['notnull' => false, 'length' => 16]);
		}

		$posts = $schema->getTable('tgp_posts');
		if (!$posts->hasColumn('approval')) {
			$posts->addColumn('approval', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'approved']);
			$posts->addColumn('approved_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$posts->addColumn('approved_at', Types::BIGINT, ['notnull' => false]);
			$posts->addColumn('review_note', Types::TEXT, ['notnull' => false]);
			$posts->addColumn('updated_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$posts->addColumn('media_owner', Types::STRING, ['notnull' => false, 'length' => 64]);
		}

		$log = $schema->getTable('tgp_log');
		if (!$log->hasColumn('actor')) {
			$log->addColumn('actor', Types::STRING, ['notnull' => false, 'length' => 64]);
			$log->addIndex(['channel_id', 'sent_at'], 'tgp_log_channel_sent');
		}

		return $schema;
	}
}
