<?php

namespace App\Observers;

use App\Models\SalesBillPayment;
use App\Services\Ledger\LedgerHooks;

class SalesBillPaymentObserver
{
    public function created(SalesBillPayment $payment): void
    {
        if ($payment->status === 'success') {
            LedgerHooks::postPayment($payment->id);
        }
    }

    public function updated(SalesBillPayment $payment): void
    {
        if ($payment->wasChanged('status') && $payment->status === 'reversed') {
            LedgerHooks::reversePayment($payment->id);
        }
    }
}