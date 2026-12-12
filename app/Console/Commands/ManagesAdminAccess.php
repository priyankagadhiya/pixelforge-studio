<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

abstract class ManagesAdminAccess extends Command
{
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
