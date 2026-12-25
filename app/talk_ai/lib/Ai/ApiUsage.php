<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The OpenAI-compatible API's counters per key (its name) and model: requests, failures and
 * their time in all (talk_ai_api_usage), as Prometheus counters in Metrics. Numbers only.
 */
class ApiUsage {
	public const TABLE = 'talk_ai_api_usage';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function add(string $key, string $model, bool $ok, float $seconds): void {
		$values = ['requests' => 1, 'failures' => $ok ? 0 : 1, 'duration_ms' => (int)round($seconds * 1000.0)];
		$key = mb_substr($key, 0, 64);
		$model = mb_substr($model, 0, 64);
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->update(self::TABLE);
			foreach ($values as $column => $value) {
				$qb->set($column, $qb->func()->add($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
			}
			$qb->where($qb->expr()->eq('key_name', $qb->createNamedParameter($key)))
				->andWhere($qb->expr()->eq('model', $qb->createNamedParameter($model)));
			if ($qb->executeStatement() > 0) {
				return;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert(self::TABLE)->values(['key_name' => $qb->createNamedParameter($key), 'model' => $qb->createNamedParameter($model)]
				+ array_map(fn (int $v) => $qb->createNamedParameter($v, IQueryBuilder::PARAM_INT), $values))->executeStatement();
		} catch (\OCP\DB\Exception) {
			// Monitoring never fails a request (another worker made the row in the meantime: one count lost).
		}
	}

	/** @return list<array{key: string, model: string, requests: int, failures: int, seconds: float}> */
	public function all(): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('*')->from(self::TABLE)->orderBy('key_name')->addOrderBy('model')->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = ['key' => (string)$row['key_name'], 'model' => (string)$row['model'], 'requests' => (int)$row['requests'],
				'failures' => (int)$row['failures'], 'seconds' => round((int)$row['duration_ms'] / 1000, 3)];
		}
		$result->closeCursor();
		return $rows;
	}
}
