<?php

namespace App\Services\SocialAuth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;

class SocialAuthHandler
{
    /**
     * The role a freshly provisioned SSO account receives.
     */
    public const DEFAULT_ROLE = 'User';

    public static function checkErrors(Request $request, $driver)
    {
        if ($driver === 'saml2') {
            // SAML2 responses arrive as a POSTed SAMLResponse (or SAMLart), not an
            // OAuth2 'code' query param, so the OAuth-style check below doesn't apply here.
            if (! $request->has('SAMLResponse') && ! $request->has('SAMLart')) {
                activityLogIt(__CLASS__, __FUNCTION__, 'error', 'SAML response is missing. Please try again.', 'auth');

                return redirect()->to('/login')
                    ->with('message', 'SAML response is missing. Please try again.');
            }
        } elseif (! $request->has('code')) {
            activityLogIt(__CLASS__, __FUNCTION__, 'error', 'Authorization code is missing. Please try again.', 'auth');

            return redirect()->to('/login')
                ->with('message', 'Authorization code is missing. Please try again.');
        }

        // SAML2 has no OAuth-style 'denied' query param -- denial/errors are
        // encoded inside the SAMLResponse body itself, so this check only
        // applies to OAuth-style drivers.
        if ($driver !== 'saml2' && $request->has('denied')) {
            activityLogIt(__CLASS__, __FUNCTION__, 'error', 'Access was denied. Please try again.', 'auth');

            return redirect()->route('login')
                ->with('message', 'Access was denied. Please try again.');
        }

        try {
            $authedUser = Socialite::driver($driver)->user();
        } catch (\Throwable $e) {
            $driverLabel = self::driverLabel($driver);
            activityLogIt(__CLASS__, __FUNCTION__, 'error', "Unable to authenticate using {$driverLabel}. Please try again. Error: " . $e->getMessage(), 'auth');

            return redirect()->route('login')
                ->with('message', "Unable to authenticate using {$driverLabel}. Please try again. Error: " . $e->getMessage());
        }

        if (! $authedUser) {
            activityLogIt(__CLASS__, __FUNCTION__, 'error', 'Your account is not registered.', 'auth');

            return redirect()->route('login')
                ->with('message', 'Your account is not registered.');
        }

        return $authedUser;
    }

    /**
     * Refuse an SSO login whose email already belongs to another rConfig account.
     *
     * The identity is never linked to that account by email: the provider's email
     * claim is not proof of ownership, so linking let anyone who could choose an
     * email at the identity provider sign in as an existing account, including an
     * Admin (GHSA-97fw-9hq8-gp54). Accounts already linked by SSO id are unaffected.
     */
    public static function refuseEmailAlreadyInUse(?string $email): RedirectResponse
    {
        activityLogIt(__CLASS__, __FUNCTION__, 'warning', "SSO login refused: the email {$email} already belongs to another account.", 'auth');

        return redirect()->route('login')
            ->with('message', 'An account with this email address already exists. Contact your administrator.');
    }

    /**
     * Human-friendly label for a driver, used in user-facing error messages.
     */
    private static function driverLabel(string $driver): string
    {
        return match ($driver) {
            'saml2' => config('services.saml2.display_name', 'SAML2'),
            default => ucfirst($driver),
        };
    }

    /**
     * Give a newly provisioned SSO account the lowest privilege role.
     *
     * None of the provider services passed `role` to updateOrCreate(), so new
     * SSO accounts silently inherited the users.role column default, which used
     * to be 'Admin'. The default is now 'User', but relying on a column default
     * for a privilege decision is what made the self-registration bug critical,
     * so set it explicitly here as well.
     *
     * Only applies on creation. An existing Administrator signing in through
     * SSO must not be demoted.
     */
    public static function assignDefaultRoleOnCreate(User $user): void
    {
        if (! $user->wasRecentlyCreated) {
            return;
        }

        if ($user->role === self::DEFAULT_ROLE) {
            return;
        }

        $user->forceFill(['role' => self::DEFAULT_ROLE])->save();
    }

    /**
     * The random password a new SSO account is created with, or nothing when the
     * account already exists.
     *
     * Rewriting it at every sign-in would end the user's other sessions, because a
     * session is only valid for the password it was opened with.
     *
     * @return array{password?: string}
     */
    public static function passwordForNewAccount(string|int|null $ssoId): array
    {
        if (User::query()->where('microsoft_id', $ssoId)->exists()) {
            return [];
        }

        return ['password' => bcrypt(str()->random(16))];
    }
}
