<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Brain;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Internal adapter for the Company Brain 0.6.0 index. No public tool accepts file IDs.
 * Call only with a complete, current, independently authorized corpus from BrainCorpus.
 * Each query intersects the supplied IDs with cb_access for the bound actor, BEFORE a
 * row limit, score, summary or relationship is calculated. No mutation or global count.
 */
final class BrainIndex {
	private const COLUMNS = [
		'docs' => ['file_id', 'name', 'mtime', 'size', 'etag', 'indexed_at', 'len', 'hash', 'top'],
		'terms' => ['file_id', 'term', 'tf'],
		'text' => ['file_id', 'body'],
		'presence' => ['file_id'],
		'facts' => ['file_id', 'kind', 'label', 'unit', 'value', 'fdate', 'body'],
	];

	public function __construct(private IDBConnection $db) {}

	/**
	 * @param array<int,array<string,mixed>> $files live admitted metadata, keyed by ID
	 * @return array<int,array<string,mixed>> current indexed documents only
	 */
	public function documents(string $actor, array $files): array {
		$out = [];
		foreach ($this->rows($actor, array_keys($files), 'docs', [], null, 20000) as $row) {
			$id = (int)$row['file_id'];
			$file = $files[$id];
			if (self::current($file, $row)) {
				$out[$id] = $row;
			}
		}
		ksort($out);
		return $out;
	}

	/** Indexer 0.6.0 stamps the first 50 ETag bytes, extraction version 5 and settings epoch. */
	public static function current(array $file, array $row): bool {
		return (string)$row['etag'] === $file['stamp']
			&& (string)$row['name'] === $file['name']
			&& (int)$row['mtime'] === $file['mtime']
			&& (int)$row['size'] === $file['size'];
	}

	/**
	 * @param array<int,array<string,mixed>> $docs current index snapshot, never caller-controlled
	 * @param list<string> $terms exact normalized terms
	 * @return list<array<string,mixed>>
	 */
	public function data(string $actor, array $docs, string $kind, array $terms = [], ?string $factKind = null, int $budget = 20000): array {
		if ($kind === 'docs') {
			throw new \LogicException('Use documents for the corpus.');
		}
		$rows = $this->rows($actor, array_keys($docs), $kind, $terms, $factKind, $budget);
		foreach ($rows as &$row) {
			$doc = $docs[(int)$row['file_id']];
			if ((string)$row['_stamp'] !== (string)$doc['etag']
				|| (int)$row['_indexed'] !== (int)$doc['indexed_at']) {
				throw new ToolFailure('The index changed during retrieval; repeat the query.');
			}
			unset($row['_stamp'], $row['_indexed']);
		}
		unset($row);
		return $rows;
	}

	/**
	 * All table and column identifiers are closed constants; user terms and IDs are bound values.
	 * A row budget breach refuses the operation, never silently ranks a partial population.
	 *
	 * @param list<int> $ids
	 * @param list<string> $terms
	 * @return list<array<string,mixed>>
	 */
	private function rows(string $actor, array $ids, string $kind, array $terms, ?string $factKind, int $budget): array {
		if ($actor === '' || !isset(self::COLUMNS[$kind]) || $budget < 1 || $budget > 200000) {
			throw new \LogicException('Invalid internal index read.');
		}
		$table = match ($kind) {
			'docs' => 'cb_docs', 'terms' => 'cb_terms', 'text', 'presence' => 'cb_text', 'facts' => 'cb_facts',
		};
		$out = [];
		foreach (array_chunk($ids, 200) as $part) {
			$qb = $this->db->getQueryBuilder();
			$columns = array_map(static fn (string $column): string => 'x.' . $column, self::COLUMNS[$kind]);
			$qb->select(...$columns)->from($table, 'x')
				->innerJoin('x', 'cb_access', 'a', $qb->expr()->eq('a.file_id', 'x.file_id'))
				->where($qb->expr()->eq('a.uid', $qb->createNamedParameter($actor)))
				->andWhere($qb->expr()->in('x.file_id', $qb->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
			if ($kind !== 'docs') {
				$qb->innerJoin('x', 'cb_docs', 'd', $qb->expr()->eq('d.file_id', 'x.file_id'))
					->addSelect('d.etag AS _stamp', 'd.indexed_at AS _indexed');
			}
			if ($kind === 'terms') {
				if ($terms === []) {
					return [];
				}
				$qb->andWhere($qb->expr()->in('x.term', $qb->createNamedParameter($terms, IQueryBuilder::PARAM_STR_ARRAY)));
			}
			if ($kind === 'facts' && $factKind !== null) {
				$qb->andWhere($qb->expr()->eq('x.kind', $qb->createNamedParameter($factKind)));
			}
			$qb->setMaxResults($budget - count($out) + 1);
			$result = $qb->executeQuery();
			try {
				foreach ($result->fetchAll() as $row) {
					$id = (int)$row['file_id'];
					if (!in_array($id, $part, true)) {
						throw new ToolFailure('Company Brain index response is unavailable.');
					}
					$out[] = $row;
					if (count($out) > $budget) {
						throw new ToolFailure('Scoped index read exceeded its budget; select a narrower folder.');
					}
				}
			} finally {
				$result->closeCursor();
			}
		}
		return $out;
	}
}
