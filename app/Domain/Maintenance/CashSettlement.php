<?php

declare(strict_types=1);

namespace App\Domain\Maintenance;

use DomainException;

/** Pure projection of trusted, persisted records for ONE approved procurement revision.
 * A transactional service must authenticate actors, lock the revision and ledger,
 * verify approvals, and enforce immutable decisions before persisting changes.
 * This class cannot authorize a payment or confirm a handover.
 */
final readonly class CashSettlement
{
    private const MAX_IDR = 999_999_999_999;

    private function __construct(
        public int $approvedCap,
        public int $committed,
        public int $disbursed,
        public int $verifiedSpend,
        public int $confirmedReturns,
        public int $pendingAdvance,
        public int $pendingSpend,
        public int $pendingReturn,
        public int $outstanding,
        public int $availableCap,
        public string $status,
        public array $byAdvance,
        public bool $purchasingDone,
    ) {}

    /**
     * @param array<int,array{id:int,amount:int|string,status:string}> $advances
     * @param array<int,array{id:int,advance_id:int,kind:string,amount:int|string,status:string}> $movements
     * Statuses: pending, confirmed, rejected. Kind: spend or return.
     * Committed cap is gross non-rejected advances; returned cash never silently
     * grants authority for another advance. Spending/returns reserve per advance
     * even before confirmation. Rejected records remain in history.
     */
    public static function project(int|string $approvedCap, array $advances, array $movements, bool $purchasingDone): self
    {
        $cap = self::idr($approvedCap);
        $rows = [];
        $committed = $disbursed = $pendingAdvance = 0;
        foreach ($advances as $advance) {
            $id = self::id($advance['id'] ?? null);
            $amount = self::idr($advance['amount'] ?? null);
            $status = self::state($advance['status'] ?? null);
            if (isset($rows[$id])) {
                throw new DomainException('Duplikat serah terima uang.');
            }
            if ($status !== 'rejected') {
                if ($amount > $cap - $committed) {
                    throw new DomainException('Komitmen uang melampaui plafon persetujuan.');
                }
                $committed += $amount;
            }
            $disbursed += $status === 'confirmed' ? $amount : 0;
            $pendingAdvance += $status === 'pending' ? $amount : 0;
            $rows[$id] = [
                'amount' => $amount, 'status' => $status,
                'verified_spend' => 0, 'confirmed_returns' => 0,
                'pending_spend' => 0, 'pending_return' => 0, 'outstanding' => 0,
            ];
        }

        $seen = [];
        foreach ($movements as $movement) {
            $id = self::id($movement['id'] ?? null);
            $advanceId = self::id($movement['advance_id'] ?? null);
            $amount = self::idr($movement['amount'] ?? null);
            $status = self::state($movement['status'] ?? null);
            $kind = $movement['kind'] ?? null;
            if (! in_array($kind, ['spend', 'return'], true) || isset($seen[$id])) {
                throw new DomainException('Jenis transaksi salah atau ID transaksi duplikat.');
            }
            $seen[$id] = true;
            if (! isset($rows[$advanceId]) || $rows[$advanceId]['status'] !== 'confirmed') {
                throw new DomainException('Transaksi membutuhkan serah terima uang yang sudah diterima.');
            }
            if ($status === 'rejected') {
                continue;
            }
            $row = &$rows[$advanceId];
            $reserved = $row['verified_spend'] + $row['confirmed_returns'] + $row['pending_spend'] + $row['pending_return'];
            if ($amount > $row['amount'] - $reserved) {
                throw new DomainException('Belanja dan pengembalian melampaui uang yang diterima.');
            }
            $key = match ([$kind, $status]) {
                ['spend', 'confirmed'] => 'verified_spend',
                ['spend', 'pending'] => 'pending_spend',
                ['return', 'confirmed'] => 'confirmed_returns',
                ['return', 'pending'] => 'pending_return',
            };
            $row[$key] += $amount;
            unset($row);
        }

        $spent = $returned = $pendingSpend = $pendingReturn = 0;
        foreach ($rows as &$row) {
            $spent += $row['verified_spend'];
            $returned += $row['confirmed_returns'];
            $pendingSpend += $row['pending_spend'];
            $pendingReturn += $row['pending_return'];
            $row['outstanding'] = $row['status'] === 'confirmed'
                ? $row['amount'] - $row['verified_spend'] - $row['confirmed_returns'] : 0;
        }
        unset($row);
        $outstanding = $disbursed - $spent - $returned;
        $state = match (true) {
            $pendingAdvance > 0 || $pendingSpend > 0 || $pendingReturn > 0 => 'pending_confirmation',
            $outstanding > 0 => 'outstanding',
            ! $purchasingDone => 'awaiting_purchase_completion',
            default => 'settled',
        };
        return new self($cap, $committed, $disbursed, $spent, $returned, $pendingAdvance,
            $pendingSpend, $pendingReturn, $outstanding, $cap - $committed, $state, $rows, $purchasingDone);
    }

    public function isSettled(): bool
    {
        return $this->status === 'settled';
    }

    private static function id(mixed $value): int
    {
        if (! is_int($value) || $value < 1) {
            throw new DomainException('ID transaksi tidak valid.');
        }
        return $value;
    }

    private static function idr(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || ! preg_match('/^[1-9][0-9]{0,11}$/D', (string) $value)
            || (int) $value > self::MAX_IDR) {
            throw new DomainException('Nominal harus berupa rupiah bulat positif yang valid.');
        }
        return (int) $value;
    }

    private static function state(mixed $value): string
    {
        if (! in_array($value, ['pending', 'confirmed', 'rejected'], true)) {
            throw new DomainException('Status konfirmasi tidak valid.');
        }
        return $value;
    }
}
