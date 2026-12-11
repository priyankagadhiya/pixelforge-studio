<?php

namespace App\Billing\Exceptions;

use App\Support\Money;
use RuntimeException;

final class PurchaseCapExceededException extends RuntimeException
{
    public function __construct(public readonly Money $remaining)
    {
        parent::__construct('The demo credit limit for this period has been reached.');
    }
}
