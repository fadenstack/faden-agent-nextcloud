<?php

declare(strict_types=1);

namespace OCA\FadenstackAgent\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Shared AI: one row per running answer (slot, a hash of the user id, a random lease id, its end). Never content. */
class Version000200Date20261218100000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('fdn_ai_leases')) {
			return null;
		}
		$table = $schema->createTable('fdn_ai_leases');
		$table->addColumn('slot', Types::SMALLINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('holder', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('lease', Types::STRING, ['notnull' => true, 'length' => 32]);
		$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true]);
		$table->setPrimaryKey(['slot']);
		$table->addUniqueIndex(['holder'], 'fdn_ail_holder');
		$table->addIndex(['expires_at'], 'fdn_ail_expiry');
		return $schema;
	}
}
