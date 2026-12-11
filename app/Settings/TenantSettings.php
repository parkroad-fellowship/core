<?php

namespace App\Settings;

use App\Models\AppSetting;

readonly class TenantSettings
{
    /**
     * @param  array<string>  $enabledFeatures
     * @param  array<string, mixed>  $deskEmails
     */
    public function __construct(
        public string $organizationName,
        public string $logoURL,
        public string $faviconURL,
        public string $primaryColor,
        public array $enabledFeatures,
        public array $deskEmails,
    ) {}

    public static function fromCentral(): self
    {
        return new self(
            organizationName: (string) config('app.name', 'Parkroad Fellowship'),
            logoURL: '/logo.png',
            faviconURL: '/favicon.ico',
            primaryColor: '#1E40AF',
            enabledFeatures: [],
            deskEmails: [],
        );
    }

    public static function fromCurrentTenant(): self
    {
        return new self(
            organizationName: (string) AppSetting::get('organization.name', config('app.name', 'Parkroad Fellowship')),
            logoURL: (string) AppSetting::get('organization.logo_url', '/logo.png'),
            faviconURL: (string) AppSetting::get('organization.favicon_url', '/favicon.ico'),
            primaryColor: (string) AppSetting::get('branding.primary_color', '#1E40AF'),
            enabledFeatures: (array) AppSetting::get('features.list', []),
            deskEmails: (array) AppSetting::get('desk_emails.map', []),
        );
    }

    /**
     * The logo as an <img> source that is safe to render: an http(s) URL as it is, or an image under
     * public/ or the public disk (public/storage) embedded as a data URI. The setting is free text, so
     * anything else gives null.
     */
    public function embeddableLogo(): ?string
    {
        if (in_array(strtolower((string) parse_url($this->logoURL, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return $this->logoURL;
        }

        if (str_contains($this->logoURL, "\0")) {
            return null;
        }

        // A missing root gives false, which would turn the prefix check into "/".
        $roots = array_filter([realpath(public_path()), realpath(public_path('storage'))]);
        $path = realpath(public_path(ltrim($this->logoURL, '/')));

        if (
            $path === false
            || !array_any($roots, static fn(string $root): bool => str_starts_with($path, $root . DIRECTORY_SEPARATOR))
            || !is_file($path)
        ) {
            return null;
        }

        $mime = (string) mime_content_type($path);

        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path));
    }
}
