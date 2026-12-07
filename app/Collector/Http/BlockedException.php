<?php

namespace App\Collector\Http;

use RuntimeException;

/** The site refused the request (bot wall, 403, 429) or answered with an error. */
final class BlockedException extends RuntimeException {}
