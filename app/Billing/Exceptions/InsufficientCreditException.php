<?php

namespace App\Billing\Exceptions;

use App\Billing\Balance;
use App\Support\Money;
use RuntimeException;

final class InsufficientCreditException extends RuntimeException
{
    public function __construct(public readonly Money $needed, public readonly Balance $balance)
    {
        parent::__construct('Not enough credit for this generation.');
    }
}
