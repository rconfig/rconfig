<?php

namespace App\Traits;

use App\Models\Device;
use Illuminate\Support\Str;

trait MaskableCredentials
{
    public function maskCredsIfEnabled($result)
    {
        if (config('rConfig.mask_device_credentials')) {
            $result->device_username = $this->mask($result->device_username);
            $result->device_password = $this->mask($result->device_password);
            $result->device_enable_password = $this->mask($result->device_enable_password);
        }

        return $result;
    }

    public function credsAreMasked($result)
    {
        if (Str::contains($result['device_username'], '*') || Str::contains($result['device_password'], '*') || Str::contains($result['device_enable_password'], '*')) {
            return true;
        }

        return false;
    }

    /**
     * Swap masked device credentials in submitted input for the stored values they were masked from.
     *
     * With MASK_DEVICE_CREDENTIALS on, the device form loads masked values and sends them back unchanged.
     * A submitted field that equals the masked form of the stored value, and differs from it, is replaced
     * by the stored value, so the masked text is never saved. Each field is checked on its own, so a newly
     * typed value is always kept, even one containing '*'.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function restoreMaskedDeviceCredentials(array $input, ?Device $stored): array
    {
        if (! config('rConfig.mask_device_credentials') || $stored === null) {
            return $input;
        }

        foreach (Device::CREDENTIAL_ATTRIBUTES as $field) {
            $storedValue = $stored->{$field};
            $submitted = $input[$field] ?? null;

            if (is_string($storedValue) && $storedValue !== '' && $submitted === $this->mask($storedValue) && $submitted !== $storedValue) {
                $input[$field] = $storedValue;
            }
        }

        return $input;
    }

    public function mask($field)
    {
        return Str::mask($field, '*', 2);
    }
}
