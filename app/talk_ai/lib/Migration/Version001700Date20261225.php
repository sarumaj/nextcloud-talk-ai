<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The OpenAI-compatible API's counters (Ai\ApiUsage), for monitoring: a row per key and
 * model with requests, failures and their time in all, never what was asked or answered.
 */
class Version001700Date20261225 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('talk_ai_api_usage')) {
			return null;
		}
		$table = $schema->createTable('talk_ai_api_usage');
		$table->addColumn('key_name', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('model', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('requests', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('failures', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('duration_ms', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->setPrimaryKey(['key_name', 'model']);
		return $schema;
	}
}
