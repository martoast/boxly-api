<?php

namespace App\Services;

/** A definitive Stripe refusal while billing; `voided` = the half-made invoice was voided and Stripe confirmed it. */
class BillingFailed extends \RuntimeException
{
    public function __construct(\Throwable $previous, public bool $voided)
    {
        parent::__construct($previous->getMessage(), (int) $previous->getCode(), $previous);
    }
}
