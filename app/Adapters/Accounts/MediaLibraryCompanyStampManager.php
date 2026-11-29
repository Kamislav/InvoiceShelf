<?php

namespace App\Adapters\Accounts;

use App\Domains\Accounts\Contracts\CompanyStampManager;
use App\Domains\Accounts\Models\Company;
use App\Support\Media\SafeFileName;

class MediaLibraryCompanyStampManager implements CompanyStampManager
{
    private const COLLECTION = 'stamp';

    public function clear(Company $company): void
    {
        $company->clearMediaCollection(self::COLLECTION);
    }

    public function replaceBase64(Company $company, string $contents, string $fileName): void
    {
        $this->clear($company);
        $company->addMediaFromBase64($contents)
            ->usingFileName(SafeFileName::from($fileName))
            ->toMediaCollection(self::COLLECTION);
    }
}
