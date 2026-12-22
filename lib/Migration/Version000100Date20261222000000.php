<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Filebell contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filebell\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261222000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$int = ['notnull' => true, 'default' => 0];

		if (!$schema->hasTable('filebell_rules')) {
			$table = $schema->createTable('filebell_rules');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('events', Types::SMALLINT, $int);
			$table->addColumn('is_recursive', Types::SMALLINT, $int);
			$table->addColumn('channels', Types::SMALLINT, $int);
			$table->addColumn('options', Types::TEXT, ['notnull' => true]);
			$table->addColumn('expires_at', Types::BIGINT, $int);
			$table->addColumn('snoozed_until', Types::BIGINT, $int);
			$table->addColumn('missing_since', Types::BIGINT, $int);
			$table->addColumn('revision', Types::STRING, ['length' => 16, 'notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'file_id'], 'filebell_rule_unique');
			$table->addIndex(['file_id'], 'filebell_rule_file');
		}

		if (!$schema->hasTable('filebell_queue')) {
			$table = $schema->createTable('filebell_queue');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('rule_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('rule_revision', Types::STRING, ['length' => 16, 'notnull' => true]);
			$table->addColumn('event', Types::SMALLINT, ['notnull' => true]);
			$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('parent_id', Types::BIGINT, $int);
			$table->addColumn('is_folder', Types::SMALLINT, $int);
			$table->addColumn('path', Types::TEXT, ['notnull' => true]);
			$table->addColumn('actor_id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('via_link', Types::SMALLINT, $int);
			$table->addColumn('link', Types::TEXT, ['notnull' => true]);
			$table->addColumn('group_key', Types::STRING, ['length' => 80, 'notnull' => true]);
			$table->addColumn('created_at', Types::BIGINT, $int);
			$table->addColumn('send_at', Types::BIGINT, $int);
			$table->addColumn('attempts', Types::SMALLINT, $int);
			$table->addColumn('lease', Types::STRING, ['length' => 32, 'notnull' => true]);
			$table->addColumn('lease_until', Types::BIGINT, $int);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['user_id', 'group_key', 'send_at'], 'filebell_queue_group');
			$table->addIndex(['lease', 'lease_until'], 'filebell_queue_lease');
		}

		if (!$schema->hasTable('filebell_recent')) {
			$table = $schema->createTable('filebell_recent');
			$table->addColumn('id', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('until_at', Types::BIGINT, $int);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['until_at'], 'filebell_recent_until');
		}
		return $schema;
	}
}
