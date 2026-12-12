<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

#[Signature('admin:grant {email : Email of an existing account}')]
#[Description('Make an existing account an admin')]
class GrantAdminCommand extends ManagesAdminAccess
{
    public function handle(): int
    {
        return $this->setAdmin((string) $this->argument('email'), true);
    }
}
