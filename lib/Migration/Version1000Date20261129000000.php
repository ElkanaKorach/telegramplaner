<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261129000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('tgp_channels')) {
			$table = $schema->createTable('tgp_channels');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('bot_token', Types::TEXT, ['notnull' => false]);
			$table->addColumn('chat_id', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('thread_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('chat_title', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('chat_type', Types::STRING, ['notnull' => false, 'length' => 32]);
			$table->addColumn('bot_username', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id'], 'tgp_channels_user');
		}

		if (!$schema->hasTable('tgp_posts')) {
			$table = $schema->createTable('tgp_posts');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$table->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('content', Types::TEXT, ['notnull' => false]);
			$table->addColumn('parse_mode', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'HTML']);
			$table->addColumn('media_path', Types::STRING, ['notnull' => false, 'length' => 4000]);
			$table->addColumn('media_file_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('media_type', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'auto']);
			$table->addColumn('silent', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('protect', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('disable_preview', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('pin', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('schedule', Types::TEXT, ['notnull' => false]);
			$table->addColumn('enabled', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$table->addColumn('next_run', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('retry_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('retry_occurrence', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('run_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('last_run', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('last_status', Types::STRING, ['notnull' => false, 'length' => 16]);
			$table->addColumn('last_error', Types::TEXT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id'], 'tgp_posts_user');
			$table->addIndex(['next_run'], 'tgp_posts_next');
			$table->addIndex(['channel_id'], 'tgp_posts_channel');
		}

		if (!$schema->hasTable('tgp_log')) {
			$table = $schema->createTable('tgp_log');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$table->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$table->addColumn('post_title', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('channel_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('occurrence', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('sent_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('message_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('error', Types::TEXT, ['notnull' => false]);
			$table->addColumn('manual', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id', 'sent_at'], 'tgp_log_user_sent');
			$table->addIndex(['post_id'], 'tgp_log_post');
		}

		return $schema;
	}
}
