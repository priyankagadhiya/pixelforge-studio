<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('admin:grant {email : Email of an existing account}')]
#[Description('Make an existing account an admin')]
class GrantAdminCommand extends Command
{
    public function handle(): int
    {
        return $this->setAdmin((string) $this->argument('email'), true);
    }

    protected function setAdmin(string $email, bool $isAdmin): int
    {
        $updated = User::query()->where('email', $email)->update(['is_admin' => $isAdmin]);

        if ($updated === 0) {
            $this->error("No account with the email {$email}.");

            return self::FAILURE;
        }

        $this->info($isAdmin ? "{$email} is now an admin." : "{$email} is no longer an admin.");

        return self::SUCCESS;
    }
}
