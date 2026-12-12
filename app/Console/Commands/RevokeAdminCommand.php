<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('admin:revoke {email : Email of an existing account}')]
#[Description('Remove admin access from an account')]
class RevokeAdminCommand extends ManagesAdminAccess
{
    public function handle(): int
    {
        return $this->setAdmin((string) $this->argument('email'), false);
    }
}
