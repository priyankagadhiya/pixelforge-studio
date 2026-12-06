<?php

namespace App\Jobs;

use RuntimeException;

/**
 * The image link or its content is not acceptable; retrying would not change that.
 */
final class ImageRefused extends RuntimeException {}
