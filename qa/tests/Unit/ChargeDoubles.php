<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\LedgerWrite;
use OpenCredits\Credits\Service\RequestCache;

final class PurchaseDbStub
{
    public bool $began = false;
    public bool $committed = false;
    public bool $rolledBack = false;
    /** @var array<int, array{table: string, row: array<string, mixed>}> */
    public array $inserts = [];
    /** @var array<int, array<string, mixed>> */
    public array $lockedRows;
    /** @var mixed */
    public $existing;
    /** @var array<string, mixed>|null */
    public $currency;

    /**
     * @param array<int, array<string, mixed>> $lockedRows
     * @param mixed $existing
     * @param array<string, mixed>|null $currency
     */
    public function __construct(array $lockedRows, $existing = null, ?array $currency = null)
    {
        $this->lockedRows = $lockedRows;
        $this->existing = $existing;
        $this->currency = $currency ?? ['decimals' => 2, 'active' => 1];
    }

    /** @return array<int, array<string, mixed>> */
    public static function validUsers(): array
    {
        return [
            ['user_id' => 1, 'user_state' => 'valid', 'is_banned' => 0],
            ['user_id' => 2, 'user_state' => 'valid', 'is_banned' => 0],
        ];
    }

    public function beginTransaction(): void
    {
        $this->began = true;
    }

    public function commit(): void
    {
        $this->committed = true;
    }

    public function rollBack(): void
    {
        $this->rolledBack = true;
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchAll($sql, array $params = []): array
    {
        return $this->lockedRows;
    }

    /** @return mixed */
    public function fetchOne($sql, array $params = [])
    {
        return $this->existing;
    }

    /** @return mixed */
    public function fetchRow($sql, $params = [])
    {
        return $this->currency;
    }

    /** @param array<string, mixed> $data */
    public function insert($table, array $data): void
    {
        $this->inserts[] = ['table' => $table, 'row' => $data];
    }
}

final class LedgerWriteSpy extends LedgerWrite
{
    public string $verdict;
    public ?int $decimals = null;
    /** @var array<int, array<string, mixed>> */
    public array $movements = [];

    /** @param mixed $db */
    public function __construct($db, string $verdict)
    {
        parent::__construct($db, static function (): int {
            return 1;
        }, RequestCache::instance());
        $this->verdict = $verdict;
    }

    public function commit(array $movement, ?array &$applied = null): string
    {
        $this->movements[] = $movement;
        $applied = null;
        if ($this->verdict === 'ok') {
            $applied = [];
            foreach ($movement['legs'] ?? [] as $leg) {
                $amount = (float)($leg['amount'] ?? 0.0);
                if ($this->decimals !== null) {
                    $amount = round($amount, $this->decimals);
                }
                $applied[] = LedgerWrite::buildAppliedLeg(
                    (int)$leg['user_id'],
                    $amount,
                    $leg['content_id'] ?? null
                );
            }
        }
        return $this->verdict;
    }
}
