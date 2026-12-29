<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreSettingsDeviceCredDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsDeviceCredRequest extends FormRequest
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
                'defaultDeviceUsername' => 'required|min:3|max:255',
                'defaultDevicePassword' => 'required|min:3|max:255',
            ];
        }

        /**
         * Route::resource() sends PUT to update() as well as PATCH, so both get the update rules.
         */
        if (in_array($this->getMethod(), ['PATCH', 'PUT'], true)) {
            $rules = [
                'defaultDeviceUsername' => 'required|min:3|max:255',
                'defaultDevicePassword' => 'required|min:3|max:255',
            ];
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreSettingsDeviceCredDTO
    {
        return new StoreSettingsDeviceCredDTO([
            'defaultDeviceUsername' => $this->defaultDeviceUsername,
            'defaultDevicePassword' => $this->defaultDevicePassword,
            'defaultEnablePassword' => $this->defaultEnablePassword,
        ]);
    }
}
