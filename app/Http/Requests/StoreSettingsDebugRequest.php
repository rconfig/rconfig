<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreSettingsDebugDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsDebugRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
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
                'deviceDebugging' => 'required',
                'phpDebugging' => 'required',
            ];
        }

        /**
         * Route::resource() sends PUT to update() as well as PATCH, so both get the update rules.
         */
        if (in_array($this->getMethod(), ['PATCH', 'PUT'], true)) {
            $rules = [
                'deviceDebugging' => 'required',
                'phpDebugging' => 'required',
            ];
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreSettingsDebugDTO
    {
        return new StoreSettingsDebugDTO([
            'deviceDebugging' => $this->deviceDebugging,
            'phpDebugging' => $this->phpDebugging,
        ]);
    }
}
