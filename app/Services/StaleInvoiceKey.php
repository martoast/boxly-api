<?php

namespace App\Services;

/** The invoice this idempotency key made was voided earlier: the retry needs a fresh Stripe key. */
class StaleInvoiceKey extends \RuntimeException
{
    public function __construct(public string $invoiceId)
    {
        parent::__construct("invoice {$invoiceId} for this key was voided");
    }
}
