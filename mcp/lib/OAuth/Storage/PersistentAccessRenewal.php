<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 George Ellenburg
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Storage;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Renew a confidential grant's access and expiry without consuming its refresh hash. */
final class PersistentAccessRenewal {
	public static function renew(IDBConnection $db, string $table, int $id, string $refreshHash, string $accessHash, int $accessExpires, int $refreshExpires): bool {
		if (!$db->inTransaction()) {
			throw new \LogicException('Access renewal requires the policy writer transaction');
		}
		$qb = $db->getQueryBuilder();
		return $qb->update($table)
			->set('access_hash', $qb->createNamedParameter($accessHash))
			->set('access_expires', $qb->createNamedParameter($accessExpires, IQueryBuilder::PARAM_INT))
			->set('refresh_expires', $qb->createNamedParameter($refreshExpires, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('refresh_hash', $qb->createNamedParameter($refreshHash)))
			->executeStatement() === 1;
	}

}
