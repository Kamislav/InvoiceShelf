<?php

namespace App\Services;

use App\Models\CompanySetting;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;

/**
 * A company's own mail configuration: the transport and sender it mails its
 * customers with instead of the global ones.
 *
 * Kept in the company settings under the same keys InvoiceShelf 3.x uses, so
 * nothing needs migrating either way. The sendmail binary is not among them:
 * it comes from MAIL_SENDMAIL_PATH alone.
 */
class CompanyMailConfigService
{
    /**
     * The company settings this configuration is stored in.
     */
    public const SETTING_KEYS = [
        'use_custom_mail_config',
        'company_mail_driver',
        'company_from_name',
        'company_from_mail',
        'company_mail_host',
        'company_mail_port',
        'company_mail_username',
        'company_mail_password',
        'company_mail_encryption',
        'company_mail_scheme',
        'company_mail_url',
        'company_mail_timeout',
        'company_mail_local_domain',
        'company_mail_mailgun_domain',
        'company_mail_mailgun_secret',
        'company_mail_mailgun_endpoint',
        'company_mail_mailgun_scheme',
        'company_mail_ses_key',
        'company_mail_ses_secret',
        'company_mail_ses_region',
    ];

    /**
     * The fields each driver stores, as the mail settings forms send them.
     */
    public const DRIVER_FIELDS = [
        'smtp' => ['mail_host', 'mail_port', 'mail_username', 'mail_password', 'mail_encryption', 'mail_scheme', 'mail_url', 'mail_timeout', 'mail_local_domain'],
        'mailgun' => ['mail_mailgun_domain', 'mail_mailgun_secret', 'mail_mailgun_endpoint', 'mail_mailgun_scheme'],
        'ses' => ['mail_ses_key', 'mail_ses_secret', 'mail_ses_region'],
        'sendmail' => [],
        'mail' => [],
    ];

    /**
     * The configuration a company's mail settings write to.
     */
    private const SNAPSHOT_KEYS = ['mail', 'services.ses', 'services.mailgun'];

    /**
     * The mail configuration as it stood before any company's was applied.
     *
     * @var array<string, mixed>|null
     */
    private ?array $globalSnapshot = null;

    /**
     * The company's own mail settings, or null when it mails with the global
     * configuration.
     *
     * @return array<string, mixed>|null
     */
    public function settings(int|string $companyId): ?array
    {
        // A field left empty in the form is stored empty and means "not set".
        $settings = CompanySetting::getSettings(self::SETTING_KEYS, $companyId)->filter(fn ($value) => filled($value))->all();

        if (($settings['use_custom_mail_config'] ?? 'NO') !== 'YES' || empty($settings['company_mail_driver'])) {
            return null;
        }

        return $settings;
    }

    /**
     * The sender the send dialogs prefill: the company's own from name and
     * address when it mails through its own configuration, otherwise the
     * global ones.
     *
     * @return array{from_name: mixed, from_mail: mixed}
     */
    public function sender(int|string|null $companyId): array
    {
        $global = $this->globalSnapshot['mail']['from'] ?? config('mail.from');
        $settings = $companyId === null ? null : $this->settings($companyId);

        if ($settings && filled($settings['company_from_mail'] ?? null)) {
            return [
                'from_name' => filled($settings['company_from_name'] ?? null) ? $settings['company_from_name'] : $global['name'],
                'from_mail' => $settings['company_from_mail'],
            ];
        }

        return [
            'from_name' => $global['name'],
            'from_mail' => $global['address'],
        ];
    }

    /**
     * Mail as the company from here on: its own transport and sender when it
     * has them, the global ones otherwise.
     *
     * The global configuration is put back first, so one company's transport
     * and sender never carry over to the next company mailed for in the same
     * process, as the recurring invoice run does for every company in turn.
     */
    public function apply(int|string $companyId): void
    {
        $this->restoreGlobalConfig();

        $settings = $this->settings($companyId);

        if (! $settings) {
            return;
        }

        $driver = $settings['company_mail_driver'];

        Config::set('mail.default', $driver);

        switch ($driver) {
            case 'smtp':
                Config::set('mail.mailers.smtp.host', $settings['company_mail_host'] ?? '127.0.0.1');
                Config::set('mail.mailers.smtp.port', $settings['company_mail_port'] ?? 2525);
                Config::set('mail.mailers.smtp.username', $settings['company_mail_username'] ?? null);
                Config::set('mail.mailers.smtp.password', $settings['company_mail_password'] ?? null);
                Config::set('mail.mailers.smtp.encryption', $settings['company_mail_encryption'] ?? 'none');
                Config::set('mail.mailers.smtp.scheme', $settings['company_mail_scheme'] ?? null);
                Config::set('mail.mailers.smtp.url', $settings['company_mail_url'] ?? null);
                Config::set('mail.mailers.smtp.timeout', $settings['company_mail_timeout'] ?? null);
                Config::set('mail.mailers.smtp.local_domain', $settings['company_mail_local_domain'] ?? null);
                break;

            case 'mailgun':
                Config::set('mail.mailers.mailgun.domain', $settings['company_mail_mailgun_domain'] ?? null);
                Config::set('mail.mailers.mailgun.secret', $settings['company_mail_mailgun_secret'] ?? null);
                Config::set('mail.mailers.mailgun.endpoint', $settings['company_mail_mailgun_endpoint'] ?? 'api.mailgun.net');
                Config::set('mail.mailers.mailgun.scheme', $settings['company_mail_mailgun_scheme'] ?? 'https');
                Config::set('services.mailgun.domain', $settings['company_mail_mailgun_domain'] ?? null);
                Config::set('services.mailgun.secret', $settings['company_mail_mailgun_secret'] ?? null);
                Config::set('services.mailgun.endpoint', $settings['company_mail_mailgun_endpoint'] ?? 'api.mailgun.net');
                break;

            case 'ses':
                Config::set('services.ses.key', $settings['company_mail_ses_key'] ?? null);
                Config::set('services.ses.secret', $settings['company_mail_ses_secret'] ?? null);
                Config::set('services.ses.region', $settings['company_mail_ses_region'] ?? 'us-east-1');
                break;
        }

        if (filled($settings['company_from_mail'] ?? null)) {
            Config::set('mail.from.address', $settings['company_from_mail']);
        }
        if (filled($settings['company_from_name'] ?? null)) {
            Config::set('mail.from.name', $settings['company_from_name']);
        }

        Mail::purge($driver);
    }

    /**
     * Put the mail configuration back as it stood before any company's was
     * applied. The first call takes the snapshot.
     */
    private function restoreGlobalConfig(): void
    {
        if ($this->globalSnapshot === null) {
            $this->globalSnapshot = collect(self::SNAPSHOT_KEYS)
                ->mapWithKeys(fn (string $key): array => [$key => config($key)])
                ->all();

            return;
        }

        foreach ($this->globalSnapshot as $key => $value) {
            Config::set($key, $value);
        }

        foreach (array_keys(config('mail.mailers', [])) as $mailer) {
            Mail::purge($mailer);
        }
    }
}
