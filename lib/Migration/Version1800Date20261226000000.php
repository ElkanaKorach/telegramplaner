<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 1.8: Livestreams mit Countdown, Erinnerungen und „Jetzt live“.
 */
class Version1800Date20261226000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('tgp_streams')) {
			$t = $schema->createTable('tgp_streams');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('channel_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'manual']);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255, 'default' => '']);
			$t->addColumn('starts_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('duration', Types::INTEGER, ['notnull' => true, 'default' => 90]);
			$t->addColumn('link', Types::TEXT, ['notnull' => false]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'planned']);
			$t->addColumn('started_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('ended_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('messages', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['channel_id', 'status'], 'tgp_streams_ch_st');
			$t->addIndex(['status', 'starts_at'], 'tgp_streams_st_at');
		}
		return $schema;
	}
}
