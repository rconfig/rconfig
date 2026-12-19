<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreSettingsTimezoneDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsTimezoneRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return auth()->check(); // returning true if user is logged in
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The same rules apply to every method. The resource route sends both PUT and PATCH to
     * update, and the value is written into .env, so no method may skip them.
     *
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'timezone' => 'required|timezone',
        ];
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreSettingsTimezoneDTO
    {
        return new StoreSettingsTimezoneDTO([
            'timezone' => $this->timezone,
        ]);
    }
}
