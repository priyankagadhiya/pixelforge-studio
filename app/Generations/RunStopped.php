<?php

namespace App\Generations;

use RuntimeException;

/**
 * Ends a reconciliation run early: rate limited, API unusable, or out of calls.
 */
final class RunStopped extends RuntimeException {}
