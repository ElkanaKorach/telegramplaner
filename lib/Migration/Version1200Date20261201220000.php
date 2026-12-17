<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Sammlungen: Verslisten (Vers des Tages/der Woche) und Zufallssammlungen (Ordner oder Liste).
 */
class Version1200Date20261201220000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('tgp_collections')) {
			$table = $schema->createTable('tgp_collections');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'list']);
			$table->addColumn('translation_label', Types::STRING, ['notnull' => false, 'length' => 120]);
			$table->addColumn('folder_path', Types::STRING, ['notnull' => false, 'length' => 4000]);
			$table->addColumn('folder_id', Types::BIGINT, ['notnull' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['kind'], 'tgp_coll_kind');
		}

		if (!$schema->hasTable('tgp_items')) {
			$table = $schema->createTable('tgp_items');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('collection_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('reference', Types::STRING, ['notnull' => false, 'length' => 120]);
			$table->addColumn('ref_key', Types::STRING, ['notnull' => false, 'length' => 32]);
			$table->addColumn('text', Types::TEXT, ['notnull' => false]);
			$table->addColumn('custom', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['collection_id', 'position'], 'tgp_items_coll');
			$table->addIndex(['ref_key'], 'tgp_items_ref');
		}

		$posts = $schema->getTable('tgp_posts');
		if (!$posts->hasColumn('verse_collection_id')) {
			$posts->addColumn('verse_collection_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$posts->addColumn('verse_mode', Types::STRING, ['notnull' => false, 'length' => 16]);
			$posts->addColumn('pool_collection_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$posts->addColumn('pool_mode', Types::STRING, ['notnull' => false, 'length' => 16]);
			$posts->addColumn('rotation', Types::TEXT, ['notnull' => false]);
		}

		$log = $schema->getTable('tgp_log');
		if (!$log->hasColumn('detail')) {
			// Was gesendet wurde, z. B. „Vers: Johannes 3,16 · Zufall: gruss“
			$log->addColumn('detail', Types::STRING, ['notnull' => false, 'length' => 500]);
		}

		return $schema;
	}
}
