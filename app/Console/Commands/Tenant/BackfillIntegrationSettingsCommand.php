<?php

namespace App\Console\Commands\Tenant;

use App\Enums\PRFIntegration;
use App\Models\AppSetting;
use App\Models\Tenant;
use App\Services\Tenancy\TenantIntegrations;
use Illuminate\Console\Command;
use Illuminate\Support\Env;
use Illuminate\Support\Str;

/**
 * One-off migration for the organisation that ran on .env credentials before integrations
 * became per-tenant: copies those values into one tenant's App Settings.
 *
 * It takes exactly one tenant on purpose: the .env credentials belong to one organisation and
 * must never be copied into another. A setting that already has a value is never overwritten,
 * so running it again is safe; a value equal to the integration's default (AppSettingSeeder
 * pre-fills those for every tenant) counts as unset. Secrets are encrypted by AppSettingObserver on save.
 */
class BackfillIntegrationSettingsCommand extends Command
{
    private const ACTION_WRITTEN = 'written';

    private const ACTION_WOULD_WRITE = 'would write';

    private const ACTION_KEPT = 'kept existing';

    private const ACTION_NO_ENV = 'no env value';

    /**
     * Env variable => [setting key, setting type].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ENV_SETTINGS = [
        'PAYSTACK_SECRET_KEY' => ['payments.paystack_secret_key', 'string'],
        'PAYSTACK_PUBLIC_KEY' => ['payments.paystack_public_key', 'string'],
        'PAYSTACK_CALLBACK_URL' => ['payments.paystack_callback_url', 'string'],
        'SMS_PROVIDER' => ['sms.driver', 'string'],
        'ADVANTA_BASE_URL' => ['sms.advanta_base_url', 'string'],
        'ADVANTA_API_KEY' => ['sms.advanta_api_key', 'string'],
        'ADVANTA_PARTNER_ID' => ['sms.advanta_partner_id', 'string'],
        'ADVANTA_SHORT_CODE' => ['sms.advanta_short_code', 'string'],
        'AFRICAS_TALKING_USERNAME' => ['sms.africas_talking_username', 'string'],
        'AFRICAS_TALKING_API_KEY' => ['sms.africas_talking_api_key', 'string'],
        'GEMINI_API_KEY' => ['ai.api_key', 'string'],
        'GEMINI_MODEL' => ['ai.model', 'string'],
        'GEMINI_MAX_OUTPUT_TOKENS' => ['ai.max_output_tokens', 'integer'],
    ];

    protected $signature = 'tenants:backfill-integrations
        {tenant : Tenant slug}
        {--dry-run : Show what would be written without saving anything}';

    protected $description = "Copy the .env integration credentials into one tenant's App Settings, never overwriting a value";

    private bool $dryRun = false;

    /**
     * @var list<array{0: string, 1: string}>
     */
    private array $rows = [];

    public function handle(TenantIntegrations $integrations): int
    {
        $tenant = Tenant::query()->where('data->slug', $this->argument('tenant'))->first();

        if ($tenant === null) {
            $this->error("No tenant with slug [{$this->argument('tenant')}].");

            return self::FAILURE;
        }

        $this->dryRun = (bool) $this->option('dry-run');

        try {
            tenancy()->initialize($tenant);

            $this->backfill();

            $this->table(['Setting', 'Action'], $this->rows);

            $integrations->load();
            $this->reportConfiguredIntegrations($integrations);
        } finally {
            tenancy()->end();
        }

        if ($this->dryRun) {
            $this->warn('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }

    private function backfill(): void
    {
        foreach (self::ENV_SETTINGS as $variable => [$key, $type]) {
            $value = Env::get($variable);

            if ($key === 'ai.model' && is_string($value)) {
                $value = Str::after($value, 'models/');
            }

            $action = $this->fillIfBlank($key, $value, $type);

            // The .env key is a Gemini key, and a provider without a key was never a working choice.
            if ($key === 'ai.api_key' && in_array($action, [self::ACTION_WRITTEN, self::ACTION_WOULD_WRITE], true)) {
                $this->fillIfBlank('ai.provider', 'gemini', 'string', replaceExisting: true);
            }
        }

        $this->fillIfBlank('firebase.service_account_json', $this->firebaseServiceAccountJSON(), 'string');
    }

    /**
     * Write the value when the tenant has none yet, or always with $replaceExisting. Values are
     * never printed: most are secrets.
     */
    private function fillIfBlank(string $key, mixed $value, string $type, bool $replaceExisting = false): string
    {
        $action = match (true) {
            blank($value) => self::ACTION_NO_ENV,
            !$replaceExisting && $this->hasOwnValue($key) => self::ACTION_KEPT,
            $this->dryRun => self::ACTION_WOULD_WRITE,
            default => self::ACTION_WRITTEN,
        };

        if ($action === self::ACTION_WRITTEN) {
            AppSetting::set($key, $type === 'integer' && is_numeric($value) ? (int) $value : $value, type: $type);
        }

        $this->rows[] = [$key, $action];

        return $action;
    }

    /**
     * Whether the tenant holds a value of its own: not blank and not the integration's default.
     */
    private function hasOwnValue(string $key): bool
    {
        $current = AppSetting::get($key);

        if (blank($current)) {
            return false;
        }

        foreach (PRFIntegration::cases() as $integration) {
            if (array_key_exists($key, $integration->defaults())) {
                $default = $integration->defaults()[$key];

                return !(is_scalar($current) && is_scalar($default) && (string) $current === (string) $default);
            }
        }

        return true;
    }

    /**
     * Contents of the service account file .env points to, or null when unset or unreadable.
     */
    private function firebaseServiceAccountJSON(): ?string
    {
        $path = Env::get('FIREBASE_CREDENTIALS') ?? Env::get('GOOGLE_APPLICATION_CREDENTIALS');

        if (!is_string($path) || $path === '') {
            return null;
        }

        foreach ([$path, base_path($path)] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $contents = file_get_contents($candidate);

                return $contents === false ? null : $contents;
            }
        }

        return null;
    }

    private function reportConfiguredIntegrations(TenantIntegrations $integrations): void
    {
        $this->table(['Integration', 'Configured'], array_map(fn(PRFIntegration $integration): array => [
            $integration->getLabel(),
            $integrations->isConfigured($integration) ? 'yes' : 'no',
        ], PRFIntegration::cases()));
    }
}
