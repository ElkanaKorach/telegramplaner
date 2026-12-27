<?php

declare(strict_types=1);

namespace OCA\TelegramPlaner\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 1.8: Countdown auch für Veranstaltungen, Hinweise in weiteren Kanälen, wiederkehrende Veranstaltungen.
 */
class Version1800Date20261227000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('tgp_streams')) {
			$t = $schema->getTable('tgp_streams');
			if (!$t->hasColumn('kind')) {
				// livestream | event
				$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'livestream']);
			}
			if (!$t->hasColumn('event_id')) {
				$t->addColumn('event_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
				$t->addIndex(['event_id'], 'tgp_streams_event');
			}
			if (!$t->hasColumn('location')) {
				$t->addColumn('location', Types::STRING, ['notnull' => false, 'length' => 255]);
			}
			if (!$t->hasColumn('settings')) {
				// eigene Einstellungen (Veranstaltungen); sonst gelten die des Kanals
				$t->addColumn('settings', Types::TEXT, ['notnull' => false]);
			}
			if (!$t->hasColumn('targets')) {
				// weitere Kanäle: {"<Kanal-ID>": {"countdown": {...}, ...}}
				$t->addColumn('targets', Types::TEXT, ['notnull' => false]);
			}
		}
		if ($schema->hasTable('tgp_events')) {
			$t = $schema->getTable('tgp_events');
			if (!$t->hasColumn('duration')) {
				$t->addColumn('duration', Types::INTEGER, ['notnull' => true, 'default' => 120]);
			}
			if (!$t->hasColumn('recurrence')) {
				$t->addColumn('recurrence', Types::TEXT, ['notnull' => false]);
			}
			if (!$t->hasColumn('countdown')) {
				$t->addColumn('countdown', Types::TEXT, ['notnull' => false]);
			}
		}
		return $schema;
	}
}
