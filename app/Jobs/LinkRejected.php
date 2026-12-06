<?php

namespace App\Jobs;

use RuntimeException;

/**
 * The signed image link answered 403: it is no longer valid.
 */
final class LinkRejected extends RuntimeException {}
