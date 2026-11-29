<?php

namespace App\Http\Requests;

use App\Services\CompanyMailConfigService;
use Illuminate\Validation\Rule;

class CompanyMailConfigurationRequest extends MailEnvironmentRequest
{
    /**
     * Get the validation rules that apply to the request: a company that turns
     * its own configuration on submits a complete one, as the global settings
     * page does.
     */
    public function rules(): array
    {
        $useCustom = [
            'use_custom_mail_config' => [
                'required',
                Rule::in(['YES', 'NO']),
            ],
        ];

        if ($this->get('use_custom_mail_config') !== 'YES') {
            return $useCustom;
        }

        $rules = array_merge(parent::rules(), $useCustom);
        $rules['mail_driver'][] = Rule::in(array_keys(CompanyMailConfigService::DRIVER_FIELDS));

        return $rules;
    }
}
