<?php

namespace App\Console\Commands;

use App\Generations\ReconcileGenerations;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pixelforge:reconcile')]
#[Description('Catch up with Pixelforge for generations and webhook events that were missed')]
class ReconcilePixelforgeCommand extends Command
{
    public function handle(ReconcileGenerations $reconcile): int
    {
        $report = $reconcile->run();

        foreach ($report as $name => $count) {
            $this->line(str_replace('_', ' ', $name).': '.$count);
        }

        return self::SUCCESS;
    }
}
