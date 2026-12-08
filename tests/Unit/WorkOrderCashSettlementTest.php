<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Maintenance\CashSettlement;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkOrderCashSettlementTest extends TestCase
{
    private static function advance(int $id, int|string $amount, string $status = 'confirmed'): array
    {
        return compact('id', 'amount', 'status');
    }

    private static function movement(int $id, int $advance_id, string $kind, int|string $amount, string $status = 'confirmed'): array
    {
        return compact('id', 'advance_id', 'kind', 'amount', 'status');
    }

    public function test_verified_spend_and_confirmed_returns_leave_outstanding_cash(): void
    {
        $balance = CashSettlement::project('1000000', [self::advance(1, 1000000)], [
            self::movement(1, 1, 'spend', 850000),
            self::movement(2, 1, 'return', 50000),
        ], true);

        $this->assertSame(100000, $balance->outstanding);
        $this->assertSame('outstanding', $balance->status);
        $this->assertSame(0, $balance->availableCap);
        $this->assertFalse($balance->isSettled());
    }

    public function test_pending_return_does_not_reduce_outstanding_cash(): void
    {
        $balance = CashSettlement::project(1000000, [self::advance(1, 1000000)], [
            self::movement(1, 1, 'spend', 850000),
            self::movement(2, 1, 'return', 150000, 'pending'),
        ], true);

        $this->assertSame(150000, $balance->outstanding);
        $this->assertSame(150000, $balance->pendingReturn);
        $this->assertSame('pending_confirmation', $balance->status);
        $this->assertFalse($balance->isSettled());
    }

    public function test_balanced_confirmed_ledger_requires_explicit_completion(): void
    {
        $advances = [self::advance(1, 600000), self::advance(2, 400000)];
        $movements = [self::movement(1, 1, 'spend', 600000), self::movement(2, 2, 'return', 400000)];
        $balance = CashSettlement::project(1000000, $advances, $movements, false);
        $this->assertSame('awaiting_purchase_completion', $balance->status);
        $this->assertSame(0, $balance->byAdvance[2]['outstanding']);
        $this->assertFalse($balance->isSettled());
        $this->assertTrue(CashSettlement::project(1000000, $advances, $movements, true)->isSettled());
    }

    public function test_pending_advance_reserves_cap_but_is_not_cash_received(): void
    {
        $balance = CashSettlement::project(1000000, [
            self::advance(1, 600000), self::advance(2, 400000, 'pending'),
        ], [self::movement(1, 1, 'spend', 500000), self::movement(2, 1, 'return', 100000)], true);

        $this->assertSame(1000000, $balance->committed);
        $this->assertSame(600000, $balance->disbursed);
        $this->assertSame(400000, $balance->pendingAdvance);
        $this->assertSame(0, $balance->availableCap);
        $this->assertFalse($balance->isSettled());
    }

    public function test_rejected_records_remain_in_history_without_counting_as_real_money(): void
    {
        $balance = CashSettlement::project(1000000, [
            self::advance(1, 1000000, 'rejected'), self::advance(2, 1000000),
        ], [self::movement(1, 2, 'spend', 1000000, 'rejected'), self::movement(2, 2, 'return', 1000000)], true);

        $this->assertSame('rejected', $balance->byAdvance[1]['status']);
        $this->assertSame(0, $balance->verifiedSpend);
        $this->assertSame(1000000, $balance->confirmedReturns);
        $this->assertSame(0, $balance->availableCap);
        $this->assertTrue($balance->isSettled());
    }

    #[DataProvider('invalidLedgers')]
    public function test_invalid_or_overcommitted_ledgers_fail_closed(array $advances, array $movements): void
    {
        $this->expectException(DomainException::class);
        CashSettlement::project(100, $advances, $movements, true);
    }

    public static function invalidLedgers(): array
    {
        return [
            'cap exceeded' => [[self::advance(1, 100), self::advance(2, 1, 'pending')], []],
            'duplicate advance' => [[self::advance(1, 100), self::advance(1, 1, 'rejected')], []],
            'pending spend reserves funds' => [[self::advance(1, 100)], [
                self::movement(1, 1, 'spend', 80, 'pending'), self::movement(2, 1, 'return', 21),
            ]],
            'advance not received' => [[self::advance(1, 100, 'pending')], [self::movement(1, 1, 'spend', 1)]],
            'cross advance overdraw' => [[self::advance(1, 50), self::advance(2, 50)], [self::movement(1, 1, 'spend', 51)]],
            'duplicate movement' => [[self::advance(1, 100)], [
                self::movement(1, 1, 'spend', 30), self::movement(1, 1, 'return', 30),
            ]],
            'unknown advance' => [[], [self::movement(1, 9, 'return', 1)]],
            'fractional rupiah' => [[self::advance(1, '1.5')], []],
            'negative rupiah' => [[self::advance(1, -1)], []],
            'unknown status' => [[self::advance(1, 1, 'approved')], []],
            'unknown kind' => [[self::advance(1, 100)], [self::movement(1, 1, 'credit', 1)]],
            'returned money does not renew cap' => [[self::advance(1, 100), self::advance(2, 1)], [
                self::movement(1, 1, 'return', 100),
            ]],
        ];
    }
}
