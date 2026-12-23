<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;

/** A company's own look. The Packo logo and tagline are never part of it. */
class Brand
{
    private const SYSTEM = "ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, 'Noto Sans', 'Noto Sans Devanagari', sans-serif";

    /** Key => [name shown, font family, has Hindi letters]. The files are in resources/css/fonts.css. */
    private const FONTS = [
        'system' => ['Device font', null, true], 'inter' => ['Inter', 'Inter Variable', false], 'manrope' => ['Manrope', 'Manrope Variable', false],
        'nunito' => ['Nunito Sans', 'Nunito Sans Variable', false], 'montserrat' => ['Montserrat', 'Montserrat Variable', false],
        'poppins' => ['Poppins', 'Poppins', true], 'mukta' => ['Mukta', 'Mukta', true], 'lora' => ['Lora', 'Lora Variable', false],
    ];

    public const DEFAULTS = ['color' => null, 'accent' => null, 'menu' => null, 'font' => 'system', 'heading' => 'system', 'corners' => 'soft', 'look' => 'light'];

    public const CORNERS = ['square', 'soft', 'round'];

    public const LOOKS = ['light', 'dark', 'auto'];

    public static function settings(Company $company): array
    {
        return [...self::DEFAULTS, ...array_intersect_key($company->settings['brand'] ?? [], self::DEFAULTS)];
    }

    /** What the screens need to draw the company's look. */
    public static function theme(Company $company): array
    {
        $s = self::settings($company);

        return [...$s, 'fontCss' => self::css($s['font']), 'headingCss' => self::css($s['heading']), 'webFonts' => $s['font'] !== 'system' || $s['heading'] !== 'system',
            'logo' => $company->logo_path ? '/settings/logo?v='.substr(md5($company->logo_path), 0, 8) : null];
    }

    /** The same look as a style sheet, for the first paint and for pages without React. */
    public static function style(Company $company): string
    {
        $t = self::theme($company);

        $colors = collect(['brand' => $t['color'], 'accent' => $t['accent'], 'menu' => $t['menu']])->filter()->map(fn ($v, $k) => "--{$k}:{$v};")->join('');

        return ':root{'.$colors."--c-font:{$t['fontCss']};--c-heading:{$t['headingCss']}}";
    }

    /** Tells the style sheet which parts the company has changed. */
    public static function attributes(Company $company): string
    {
        $t = self::theme($company);

        return collect(['data-brand' => $t['color'], 'data-accent' => $t['accent'], 'data-menu' => $t['menu']])->filter()->keys()->push("data-corners=\"{$t['corners']}\"")->join(' ');
    }

    /** The company to greet on the sign-in page. With several companies on one server, nobody is named before signing in. */
    public static function onlyCompany(): ?Company
    {
        $two = Company::limit(2)->get();

        return $two->count() === 1 ? $two->first() : null;
    }

    public static function fonts(): array
    {
        return array_map(fn ($key, $f) => ['key' => $key, 'name' => $f[0], 'css' => self::css($key), 'hindi' => $f[2]], array_keys(self::FONTS), self::FONTS);
    }

    public static function fontKeys(): array
    {
        return array_keys(self::FONTS);
    }

    private static function css(string $key): string
    {
        $family = self::FONTS[$key][1] ?? null;

        return $family ? "'{$family}', ".self::SYSTEM : self::SYSTEM;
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

    /** The brand colour, darkened only as far as needed to be easy to read on white paper. */
    public static function ink(Company $company): string
    {
        $rgb = array_map(hexdec(...), str_split(substr(self::settings($company)['color'] ?? '#5a2d17', 1), 2));
        while (1.05 / (self::luminance($rgb) + 0.05) < 4.5) {
            $rgb = array_map(fn ($c) => (int) ($c * 0.94), $rgb);
        }

        return vsprintf('#%02x%02x%02x', $rgb);
    }

    private static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(fn ($c) => ($c /= 255) <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
