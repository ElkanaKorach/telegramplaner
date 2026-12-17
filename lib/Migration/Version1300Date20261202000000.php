<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 1.3: Team-Werkzeuge, Telegram-Rückkanal, Umfragen, Archiv, Vorlagen, Ereignisse, Reihen.
 */
class Version1300Date20261202000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$posts = $schema->getTable('tgp_posts');
		if (!$posts->hasColumn('options')) {
			$posts->addColumn('options', Types::TEXT, ['notnull' => false]);
			$posts->addColumn('series_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$posts->addColumn('event_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$posts->addColumn('follow_post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$posts->addColumn('approval_stage', Types::INTEGER, ['notnull' => false]);
			$posts->addIndex(['follow_post_id'], 'tgp_posts_follow');
			$posts->addIndex(['series_id'], 'tgp_posts_series');
			$posts->addIndex(['event_id'], 'tgp_posts_event');
		}

		$channels = $schema->getTable('tgp_channels');
		if (!$channels->hasColumn('options')) {
			$channels->addColumn('options', Types::TEXT, ['notnull' => false]);
			$channels->addColumn('state', Types::TEXT, ['notnull' => false]);
		}

		$log = $schema->getTable('tgp_log');
		if (!$log->hasColumn('content')) {
			$log->addColumn('content', Types::TEXT, ['notnull' => false]);
			$log->addColumn('media_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$log->addColumn('media_file_id', Types::BIGINT, ['notnull' => false]);
			$log->addColumn('media_owner', Types::STRING, ['notnull' => false, 'length' => 64]);
			$log->addColumn('chat_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$log->addColumn('message_ids', Types::STRING, ['notnull' => false, 'length' => 500]);
			$log->addColumn('kind', Types::STRING, ['notnull' => false, 'length' => 16]);
			$log->addColumn('topics', Types::STRING, ['notnull' => false, 'length' => 1000]);
		}

		$items = $schema->getTable('tgp_items');
		if (!$items->hasColumn('reference2')) {
			$items->addColumn('reference2', Types::STRING, ['notnull' => false, 'length' => 120]);
			$items->addColumn('ref_key2', Types::STRING, ['notnull' => false, 'length' => 32]);
			$items->addColumn('text2', Types::TEXT, ['notnull' => false]);
			$items->addColumn('custom2', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}
		$collections = $schema->getTable('tgp_collections');
		if (!$collections->hasColumn('pairs')) {
			$collections->addColumn('pairs', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		}

		$this->table($schema, 'tgp_verse_history', function ($t) {
			$t->addColumn('collection_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('item_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('post_title', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('sent_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('manual', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addIndex(['collection_id', 'item_id'], 'tgp_vh_item');
			$t->addIndex(['collection_id', 'sent_at'], 'tgp_vh_time');
		});

		$this->table($schema, 'tgp_versions', function ($t) {
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addIndex(['post_id'], 'tgp_versions_post');
		});

		$this->table($schema, 'tgp_trash', function ($t) {
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('deleted_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('deleted_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addIndex(['channel_id'], 'tgp_trash_channel');
		});

		$this->table($schema, 'tgp_comments', function ($t) {
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('text', Types::TEXT, ['notnull' => false]);
			$t->addIndex(['post_id'], 'tgp_comments_post');
		});

		$this->table($schema, 'tgp_approvals', function ($t) {
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('stage', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addIndex(['post_id'], 'tgp_approvals_post');
		});

		$this->table($schema, 'tgp_editing', function ($t) {
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('seen_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addIndex(['post_id'], 'tgp_editing_post');
		});

		$this->table($schema, 'tgp_tg_links', function ($t) {
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('bot_id', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('chat_id', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('username', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('code', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('code_expires', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addIndex(['user_id'], 'tgp_links_user');
			$t->addIndex(['bot_id', 'chat_id'], 'tgp_links_chat');
			$t->addIndex(['code'], 'tgp_links_code');
		});

		$this->table($schema, 'tgp_polls', function ($t) {
			$t->addColumn('log_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('chat_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('message_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('poll_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question', Types::TEXT, ['notnull' => false]);
			$t->addColumn('options', Types::TEXT, ['notnull' => false]);
			$t->addColumn('counts', Types::TEXT, ['notnull' => false]);
			$t->addColumn('total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('closed', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('close_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('quiz', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('correct', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addIndex(['poll_id'], 'tgp_polls_poll');
			$t->addIndex(['post_id'], 'tgp_polls_post');
		});

		$this->table($schema, 'tgp_actions', function ($t) {
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('post_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('chat_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('message_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('due_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('until_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('step', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => false]);
			$t->addColumn('attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_error', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addIndex(['due_at'], 'tgp_actions_due');
		});

		$this->table($schema, 'tgp_events', function ($t) {
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('starts_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('timezone', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('link', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		});

		$this->table($schema, 'tgp_series', function ($t) {
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('link_previous', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		});

		$this->table($schema, 'tgp_templates', function ($t) {
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('data', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		});

		$this->table($schema, 'tgp_places', function ($t) {
			$t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 120]);
			$t->addColumn('latitude', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('longitude', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('timezone', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addIndex(['user_id'], 'tgp_places_user');
		});

		return $schema;
	}

	private function table(ISchemaWrapper $schema, string $name, callable $columns): void {
		if ($schema->hasTable($name)) {
			return;
		}
		$table = $schema->createTable($name);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$columns($table);
		$table->setPrimaryKey(['id']);
	}
}
