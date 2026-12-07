<?php

namespace App\Services\Ledger;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class LedgerPostingService
{
    /**
     * Post one balanced voucher. Idempotent on $postingKey.
     *
     * $lines: [['account_id'=>, 'debit'=>, 'credit'=>, 'party_type'=>?, 'party_id'=>?, 'description'=>?], ...]
     * Returns the journal_entries id.
     */
    public function post(
        int $storeId,
        ?int $branchId,
        string $date,
        string $voucherType,
        ?string $postingKey,
        array $lines,
        ?string $narration = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null
    ): int {
        $lines = array_values(array_filter($lines, fn ($l) => round(($l['debit'] ?? 0) + ($l['credit'] ?? 0), 2) > 0));

        if (count($lines) < 2) {
            throw new RuntimeException('A journal entry needs at least two non-zero lines.');
        }

        $debit = round(array_sum(array_column($lines, 'debit')), 2);
        $credit = round(array_sum(array_column($lines, 'credit')), 2);

        if (abs($debit - $credit) > 0.009) {
            throw new RuntimeException("Unbalanced entry ({$voucherType} {$postingKey}): debit {$debit}, credit {$credit}.");
        }

        $this->assertPeriodOpen($storeId, $date);

        return DB::transaction(function () use (
            $storeId, $branchId, $date, $voucherType, $postingKey, $lines, $narration, $referenceType, $referenceId, $userId
        ) {
            if ($postingKey) {
                $existing = DB::table('journal_entries')
                    ->where('store_id', $storeId)->where('posting_key', $postingKey)
                    ->lockForUpdate()->value('id');
                if ($existing) {
                    return (int) $existing; // already posted
                }
            }

            $entryId = DB::table('journal_entries')->insertGetId([
                'store_id' => $storeId,
                'branch_id' => $branchId,
                'entry_number' => 'TMP-' . uniqid(),
                'posting_key' => $postingKey,
                'entry_date' => $date,
                'voucher_type' => $voucherType,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'narration' => $narration ? mb_substr($narration, 0, 500) : null,
                'status' => 'posted',
                'created_by' => $userId,
                'posted_by' => $userId,
                'posted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('journal_entries')->where('id', $entryId)->update([
                'entry_number' => $this->prefix($voucherType) . '-' . str_pad((string) $entryId, 6, '0', STR_PAD_LEFT),
            ]);

            $rows = [];
            foreach ($lines as $l) {
                $rows[] = [
                    'store_id' => $storeId,
                    'journal_entry_id' => $entryId,
                    'account_id' => $l['account_id'],
                    'party_type' => $l['party_type'] ?? null,
                    'party_id' => $l['party_id'] ?? null,
                    'description' => isset($l['description']) ? mb_substr($l['description'], 0, 255) : null,
                    'debit' => round($l['debit'] ?? 0, 2),
                    'credit' => round($l['credit'] ?? 0, 2),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            DB::table('journal_entry_lines')->insert($rows);

            return $entryId;
        });
    }

    /** Post a mirror-image entry and mark the original as reversed. Entries are never edited. */
    public function reverse(int $entryId, ?string $date = null, ?string $reason = null, ?int $userId = null): int
    {
        $entry = DB::table('journal_entries')->where('id', $entryId)->first();
        if (!$entry || $entry->status === 'reversed') {
            throw new RuntimeException('Entry not found or already reversed.');
        }

        $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $entryId)->get()->map(fn ($l) => [
            'account_id' => $l->account_id,
            'debit' => (float) $l->credit,
            'credit' => (float) $l->debit,
            'party_type' => $l->party_type,
            'party_id' => $l->party_id,
            'description' => 'Reversal: ' . $l->description,
        ])->all();

        $reverseId = $this->post(
            $entry->store_id, $entry->branch_id, $date ?? now()->toDateString(), 'reversal',
            $entry->posting_key ? $entry->posting_key . ':reversal' : null,
            $lines, trim('Reversal of ' . $entry->entry_number . ' ' . $reason),
            $entry->reference_type, $entry->reference_id, $userId
        );

        DB::table('journal_entries')->where('id', $entryId)->update([
            'status' => 'reversed', 'reversed_entry_id' => $reverseId, 'updated_at' => now(),
        ]);

        return $reverseId;
    }

    private function assertPeriodOpen(int $storeId, string $date): void
    {
        $closed = DB::table('accounting_periods')
            ->where('store_id', $storeId)->where('status', 'closed')
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists();

        if ($closed) {
            throw new RuntimeException("Accounting period containing {$date} is closed.");
        }
    }

    private function prefix(string $voucherType): string
    {
        return match ($voucherType) {
            'opening' => 'OB',
            'sale' => 'SAL',
            'receipt' => 'RCT',
            'payment' => 'PAY',
            'purchase' => 'PUR',
            'expense' => 'EXP',
            'reversal' => 'REV',
            default => 'JV',
        };
    }
}