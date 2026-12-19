<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreCategoryDTO;
use Illuminate\Foundation\Http\FormRequest;

class StoreCategoryRequest extends FormRequest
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
     * @return array
     */
    public function rules()
    {
        $rules = [];

        if ($this->getMethod() == 'POST') {
            $rules = [
                'categoryName' => 'required|unique:categories|max:255|alpha_dash',
            ];
        }

        /**
         * Route::resource() sends PUT to update() as well as PATCH, so both get the update rules.
         */
        if (in_array($this->getMethod(), ['PATCH', 'PUT'], true)) {
            $rules = [
                'categoryName' => 'required|max:255|alpha_dash',
            ];
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreCategoryDTO
    {
        return new StoreCategoryDTO([
            'categoryName' => $this->categoryName,
            'categoryDescription' => $this->categoryDescription,
            'badgeColor' => $this->badgeColor ?? null,
        ]);
    }
}
