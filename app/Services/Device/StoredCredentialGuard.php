<?php

namespace App\Services\Device;

use App\Models\Device;
use App\Models\User;
use App\Traits\MaskableCredentials;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Keeps stored device credentials on the connection an Admin set up, while
 * MASK_DEVICE_CREDENTIALS is on.
 *
 * The one rule: an account that sees credentials masked cannot change where or how a
 * stored login is sent. It may still change those settings when no stored login is kept,
 * which means every login field is typed again and no credential set is used.
 *
 * Every path that writes a device's connection settings or a connection template calls
 * this class. Add a new path here, not as a check of its own.
 */
class StoredCredentialGuard
{
    use MaskableCredentials;

    /** Request attribute set by the REST API token middleware. Every token has full Admin rights. */
    public const API_TOKEN_ATTRIBUTE = 'rconfig_api_token';

    /**
     * Device columns that decide where a login is sent, how it is sent, or what the
     * connection saves of the login exchange.
     *
     * @var list<string>
     */
    public const CONNECTION_FIELDS = [
        'device_ip',
        'device_port_override',
        'device_template',
        'device_main_prompt',
        'device_enable_prompt',
    ];

    private const SET_MESSAGE = 'Credential masking is on, so only an Admin can assign a credential set to a device.';

    private const SET_IN_USE_MESSAGE = 'Credential masking is on and this device uses a credential set, so only an Admin can change this field.';

    private const OWN_LOGIN_MESSAGE = 'Credential masking is on. To change this field, enter the username and passwords again, or ask an Admin.';

    private const TEMPLATE_MESSAGE = 'Credential masking is on, so only an Admin can add, change or import connection templates.';

    public function __construct(private Request $request) {}

    /**
     * Refuse a device write that would send a stored login over a different connection.
     *
     * @param  array<string, mixed>  $changes  Columns being written. A column left out keeps its stored value.
     * @param  Device|null  $baseline  The device the login is stored on: the device being edited, or the source of a clone.
     *
     * @throws ValidationException
     */
    public function ensureDeviceChangeAllowed(array $changes, ?Device $baseline = null): void
    {
        if (! $this->applies()) {
            return;
        }

        $storedSet = $this->credentialSet($baseline?->device_cred_id);
        $newSet = array_key_exists('device_cred_id', $changes) ? $this->credentialSet($changes['device_cred_id']) : $storedSet;
        $usesSet = $newSet !== '';

        if ($usesSet && $newSet !== $storedSet) {
            throw ValidationException::withMessages(['device_cred_id' => self::SET_MESSAGE]);
        }

        if ($baseline === null || (! $usesSet && ! $this->keepsOwnLogin($changes, $baseline))) {
            return;
        }

        foreach (self::CONNECTION_FIELDS as $field) {
            if (array_key_exists($field, $changes) && $this->comparable($changes[$field]) !== $this->comparable($baseline->{$field})) {
                throw ValidationException::withMessages([$field => $usesSet ? self::SET_IN_USE_MESSAGE : self::OWN_LOGIN_MESSAGE]);
            }
        }
    }

    /**
     * Refuse the same change to several devices, before any of them is written.
     *
     * @param  array<int, mixed>  $deviceIds
     * @param  array<string, mixed>  $changes
     *
     * @throws ValidationException
     */
    public function ensureBulkChangeAllowed(array $deviceIds, array $changes): void
    {
        if (! $this->applies()) {
            return;
        }

        Device::whereIn('id', $deviceIds)->get()->each(fn (Device $device) => $this->ensureDeviceChangeAllowed($changes, $device));
    }

    /**
     * Refuse a template write. A template sets the protocol, the port and the prompt the
     * password is typed at, for every device that uses it.
     *
     * @throws ValidationException
     */
    public function ensureTemplateChangeAllowed(): void
    {
        if ($this->applies()) {
            throw ValidationException::withMessages(['code' => self::TEMPLATE_MESSAGE]);
        }
    }

    private function applies(): bool
    {
        $user = $this->request->user();

        return config('rConfig.mask_device_credentials')
            && $user instanceof User
            && ! $user->isAdmin()
            && $this->request->attributes->get(self::API_TOKEN_ATTRIBUTE) !== true;
    }

    /**
     * True when the write keeps at least one stored login field the account cannot read:
     * the field is left out, or comes back as its masked text.
     *
     * @param  array<string, mixed>  $changes
     */
    private function keepsOwnLogin(array $changes, Device $baseline): bool
    {
        foreach (Device::CREDENTIAL_ATTRIBUTES as $field) {
            $stored = $baseline->{$field};

            if (! is_string($stored) || $stored === '' || $this->mask($stored) === $stored) {
                continue;
            }

            if (! array_key_exists($field, $changes) || $changes[$field] === $this->mask($stored)) {
                return true;
            }
        }

        return false;
    }

    /** The credential set id as text, or an empty string when no set is used. */
    private function credentialSet(mixed $value): string
    {
        $value = $this->comparable($value);

        return $value === '0' ? '' : $value;
    }

    /** Text form for comparing. Anything that is not a plain value never equals a stored one. */
    private function comparable(mixed $value): string
    {
        return $value === null || is_scalar($value) ? trim((string) $value) : 'not a plain value';
    }
}
