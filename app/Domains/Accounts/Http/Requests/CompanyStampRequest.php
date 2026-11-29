<?php

namespace App\Domains\Accounts\Http\Requests;

use App\Rules\Base64Mime;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The envelope carrying a new company stamp, the stamp and signature image
 * printed in the signature box of templates that have one.
 *
 * Same shape as CompanyLogoRequest: an optional JSON document holding a file
 * name and a data URI, plus an unchecked removal flag the controller reads
 * straight off the request.
 */
class CompanyStampRequest extends FormRequest
{
    /** Image types the stamp may be. PNG keeps a transparent background. */
    private const ALLOWED_TYPES = ['jpg', 'png'];

    /**
     * Ownership of the company is settled by the gate in the controller.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'company_stamp' => [
                'nullable',
                new Base64Mime(self::ALLOWED_TYPES),
            ],
        ];
    }
}
