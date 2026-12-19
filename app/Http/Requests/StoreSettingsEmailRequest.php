<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreSettingsEmailDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsEmailRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Changing the mail server is Admin only, because every mail rConfig sends
     * uses it, password reset links included. The route carries the `admin`
     * middleware as well; this is a second, independent check so the rule does
     * not rest on routing alone.
     */
    public function authorize(): bool
    {
        $actingUser = $this->user();

        return $actingUser !== null && $actingUser->isAdmin();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $rules = [];

        if ($this->getMethod() == 'POST') {
            $rules = [
                'deviceEmailging' => 'required',
                'phpEmailging' => 'required',
            ];
        }

        /**
         * Route::resource() sends PUT to update() as well as PATCH, so both get the update rules.
         */
        if (in_array($this->getMethod(), ['PATCH', 'PUT'], true)) {
            if ($this->mail_authcheck === true || $this->mail_authcheck === 'true') {
                $rules = [
                    'mail_host' => 'required|min:3|max:255',
                    'mail_port' => 'required|min:1|max:255',
                    'mail_from_email' => 'required|min:3|max:255|email',
                    'mail_to_email' => 'required|min:3|max:255',
                    'mail_encryption' => 'required|min:3|max:255',
                    'mail_verify_peer' => 'nullable|boolean',
                    'mail_auto_tls' => 'nullable|boolean',
                ];
            } else {
                $rules = [
                    'mail_host' => 'required|min:3|max:255',
                    'mail_port' => 'required|min:1|max:255',
                    'mail_from_email' => 'required|min:3|max:255|email',
                    'mail_to_email' => 'required|min:3|max:255',
                    'mail_verify_peer' => 'nullable|boolean',
                    'mail_auto_tls' => 'nullable|boolean',
                ];
            }
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreSettingsEmailDTO
    {
        return new StoreSettingsEmailDTO([
            'mail_host' => $this->mail_host,
            'mail_port' => (int) $this->mail_port,
            'mail_from_email' => $this->mail_from_email,
            'mail_to_email' => $this->mail_to_email,
            'mail_authcheck' => $this->mail_authcheck,
            'mail_username' => $this->mail_username,
            'mail_password' => $this->mail_password,
            'mail_driver' => $this->mail_driver,
            'mail_encryption' => $this->mail_authcheck === false ? null : $this->mail_encryption,
            'mail_verify_peer' => (int) $this->boolean('mail_verify_peer'),
            'mail_auto_tls' => (int) $this->boolean('mail_auto_tls'),
        ]);
    }
}
