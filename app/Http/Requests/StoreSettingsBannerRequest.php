<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreSettingsBannerDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreSettingsBannerRequest extends FormRequest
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
                'login_banner' => 'required',
            ];
        }

        /**
         * Route::resource() sends PUT to update() as well as PATCH, so both get the update rules.
         */
        if (in_array($this->getMethod(), ['PATCH', 'PUT'], true)) {
            $rules = [
                'login_banner' => 'required',
            ];
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreSettingsBannerDTO
    {
        return new StoreSettingsBannerDTO([
            'login_banner' => $this->login_banner,
        ]);
    }
}
