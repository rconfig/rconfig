<?php

namespace App\Http\Requests;

use App\DataTransferObjects\StoreDeviceDTO;
use App\Rules\CategoryHasCommands;
use App\Rules\DeviceCredIdIsValid;
use App\Rules\DeviceIpIsValid;
use App\Rules\DeviceNameIsPathSafe;
use Illuminate\Foundation\Http\FormRequest;

class StoreDeviceRequest extends FormRequest
{
    public function authorize()
    {
        return auth()->check(); // returning true if user is logged in
    }

    protected function prepareForValidation()
    {
        if (isset($this->request->all()['device_tags'])) {
            // check if isset($this->request->all()['device_tags'][0]['id'] as this is a manual ui request. REST API requests will have an array of ids [1, 2] etc..
            if (isset($this->request->all()['device_tags'][0]['id'])) {
                $this->merge([
                    'device_tags' => collect($this->request->all()['device_tags'])->pluck('id'),
                ]);
            }
        }

        if (isset($this->request->all()['device_vendor'])) {
            // check if it's an object array from UI or already an ID array from REST API
            if (isset($this->request->all()['device_vendor'][0]['id'])) {
                $this->merge([
                    'device_vendor' => collect($this->request->all()['device_vendor'])->pluck('id'),
                ]);
            }
        }

        if (isset($this->request->all()['device_template'])) {
            // check if it's an object array from UI or already an ID array from REST API
            if (isset($this->request->all()['device_template'][0]['id'])) {
                $this->merge([
                    'device_template' => collect($this->request->all()['device_template'])->pluck('id'),
                ]);
            }
        }
    }

    public function rules()
    {
        $rules = [];

        // dd($this->request);
        if ($this->getMethod() == 'POST') {
            $rules = [
                'device_name' => ['required', 'unique:devices', 'min:5', 'max:255', 'regex:/^\S*$/u', new DeviceNameIsPathSafe],
                'device_ip' => new DeviceIpIsValid,
                'device_port_override' => 'nullable|integer|min:1|max:65535',
                'device_vendor' => 'required',
                'device_cred_id' => new DeviceCredIdIsValid,
                'device_model' => 'required|max:255|min:2',
                'device_category_id' => ['required', 'max:255', new CategoryHasCommands],
                'device_tags' => 'required',
                'device_template' => 'required',
                'device_main_prompt' => 'required',
            ];
        }

        if ($this->getMethod() == 'PATCH') {
            $rules = [
                'device_name' => ['required', 'min:5', 'max:255', 'regex:/^\S*$/u', new DeviceNameIsPathSafe],
                'device_ip' => new DeviceIpIsValid,
                'device_port_override' => 'nullable',
                'device_vendor' => 'required',
                'device_cred_id' => new DeviceCredIdIsValid,
                'device_model' => 'required|max:255|min:2',
                'device_category_id' => ['required', 'max:255', new CategoryHasCommands],
                'device_tags' => 'required|max:255',
                'device_template' => 'required',
                'device_main_prompt' => 'required',
            ];
        }

        /**
         * PUT reaches update() as well. The other fields are left to the wider PUT review
         * (RCO-2500), but the name is used as a folder on disk, so it is always checked.
         */
        if ($this->getMethod() == 'PUT') {
            $rules = [
                'device_name' => ['sometimes', 'required', 'min:5', 'max:255', 'regex:/^\S*$/u', new DeviceNameIsPathSafe],
            ];
        }

        return $rules;
    }

    /**
     * Build and return a DTO.
     */
    public function toDTO(): StoreDeviceDTO
    {
        return new StoreDeviceDTO([
            'device_name' => $this->device_name,
            'device_ip' => $this->device_ip,
            'device_port_override' => $this->device_port_override,
            'device_vendor' => $this->device_vendor,
            'device_default_creds_on' => $this->device_default_creds_on,
            'device_username' => $this->device_username,
            'device_password' => $this->device_password,
            'device_enable_password' => $this->device_enable_password,
            'device_cred_id' => $this->device_cred_id,
            'ssh_key_id' => $this->ssh_key_id,
            'device_main_prompt' => $this->device_main_prompt,
            'device_enable_prompt' => $this->device_enable_prompt,
            'device_category_id' => $this->device_category_id,
            'device_tags' => $this->device_tags,
            'device_template' => $this->device_template,
            'device_model' => $this->device_model,
            'device_version' => $this->device_version,
            'device_added_by' => $this->device_added_by,
            'status' => $this->status,
            'last_seen' => $this->last_seen,
        ]);
    }
}
