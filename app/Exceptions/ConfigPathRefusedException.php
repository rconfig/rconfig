<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A config was not saved because its category or device name would place it outside the
 * config data directory. See FileOperations::assertPathSegmentsAreSafe().
 */
class ConfigPathRefusedException extends RuntimeException {}
