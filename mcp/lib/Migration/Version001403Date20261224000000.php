<?php
/* SPDX-FileCopyrightText: 2026 George Ellenburg
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use Closure;
use OCA\Mcp\Db\OAuthClientsMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version001403Date20261224000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable(OAuthClientsMapper::TABLE);
		if ($table->hasColumn('secret_hash')) { return null; }
		$table->addColumn('secret_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
		return $schema;
	}
}
