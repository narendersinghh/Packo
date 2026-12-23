<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;

/** What a company may change: its logo, the corners and the light or dark start. Packo's own logo, colours and fonts are the same for everyone. */
class Brand
{
    public const DEFAULTS = ['corners' => 'soft', 'look' => 'light'];

    public const CORNERS = ['square', 'soft', 'round'];

    public const LOOKS = ['light', 'dark', 'auto'];

    public static function settings(Company $company): array
    {
        return [...self::DEFAULTS, ...array_intersect_key($company->settings['brand'] ?? [], self::DEFAULTS)];
    }

    public static function theme(Company $company): array
    {
        return [...self::settings($company), 'logo' => $company->logo_path ? '/settings/logo?v='.substr(md5($company->logo_path), 0, 8) : null];
    }

    /** The company to greet on the sign-in page. With several companies on one server, nobody is named before signing in. */
    public static function onlyCompany(): ?Company
    {
        $two = Company::limit(2)->get();

        return $two->count() === 1 ? $two->first() : null;
    }

    /** The logo inside the page itself, for PDFs and for pages opened without signing in. */
    public static function logoData(Company $company): ?string
    {
        $disk = Storage::disk('local');
        if (! $company->logo_path || ! $disk->exists($company->logo_path)) {
            return null;
        }

        return 'data:image/'.(str_ends_with($company->logo_path, '.png') ? 'png' : 'jpeg').';base64,'.base64_encode($disk->get($company->logo_path));
    }
}
