<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Reject device names that could escape the config data directory.
 *
 * Downloaded configs are saved under {data}/{category}/{device_name}/, so the name is used
 * as a single folder name. A name containing a path separator or '..' would move that folder
 * outside the data directory (GHSA-rxx7-5j32-q8gq). This is a deny list rather than a strict
 * allow list, so existing devices with unusual but harmless names can still be edited.
 */
class DeviceNameIsPathSafe implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (preg_match('/[\/\\\\\x00-\x1F\x7F]/', $value) === 1 || str_contains($value, '..')) {
            $fail('The :attribute must not contain slashes, backslashes, ".." or control characters.');
        }
    }
}
