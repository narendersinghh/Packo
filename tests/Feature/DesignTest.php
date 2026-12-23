<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Support\Brand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DesignTest extends TestCase
{
    private function look(array $more = []): array
    {
        return [...Brand::DEFAULTS, 'name' => 'Sharma Movers', 'color' => '#1d4ed8', 'accent' => '#fbbf24', 'menu' => '#172554', 'font' => 'poppins', 'heading' => 'lora', 'corners' => 'round', 'look' => 'auto', ...$more];
    }

    private function picture(): UploadedFile
    {
        $image = imagecreatetruecolor(900, 300);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent('logo.png', ob_get_clean());
    }

    public function test_a_company_gets_its_own_look_and_the_packo_logo_stays(): void
    {
        Storage::fake('local');
        $this->post('/design', $this->look(['logo' => $this->picture()]))->assertSessionHasNoErrors();
        $company = Company::firstOrFail();
        $this->assertSame('Sharma Movers', $company->name);
        [$w, $h] = getimagesizefromstring($logo = Storage::disk('local')->get($company->logo_path));
        $this->assertSame([480, 160], [$w, $h]);
        $this->assertSame(127, imagecolorat(imagecreatefromstring($logo), 5, 5) >> 24, 'The see-through background is kept.');
        $this->get('/')->assertSee('--brand:#1d4ed8', false)->assertSee('data-menu', false)->assertSee("'Poppins'", false);
        $this->get('/settings/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        auth()->logout();
        $this->get('/login')->assertSee('Every move, on track')->assertSee('Sharma Movers')->assertSee('data:image/png', false);
        $this->company('Second Movers', 'admin@second.test');
        auth()->logout();
        $this->get('/login')->assertSee('Every move, on track')->assertDontSee('Sharma Movers');
    }

    public function test_replacing_or_removing_the_logo_deletes_the_old_file(): void
    {
        Storage::fake('local');
        $this->post('/design', $this->look(['logo' => $this->picture()]));
        $first = Company::first()->logo_path;
        $this->post('/design', $this->look(['logo' => $this->picture()]));
        $second = Company::first()->logo_path;
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);
        $this->post('/design', $this->look());
        $this->assertSame($second, Company::first()->logo_path);
        $this->post('/design', $this->look(['remove_logo' => true]));
        $this->assertNull(Company::first()->logo_path);
        Storage::disk('local')->assertMissing($second);
    }

    public function test_only_safe_values_and_only_admins(): void
    {
        foreach (['color' => 'red;}body{display:none', 'menu' => '#12345', 'font' => 'evil', 'corners' => 'wavy', 'look' => 'neon', 'name' => ''] as $field => $value) {
            $this->post('/design', $this->look([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->post('/design', $this->look(['logo' => UploadedFile::fake()->createWithContent('logo.png', '<svg onload="alert(1)"/>')]))->assertSessionHasErrors('logo');
        $this->on($this->sales)->get('/design')->assertForbidden();
        $this->post('/design', $this->look())->assertForbidden();
    }

    public function test_brand_colour_on_paper_is_always_readable(): void
    {
        $company = Company::firstOrFail();
        foreach (['#ffff00', '#ffffff', '#fbbf24', '#1d4ed8', '#000000'] as $color) {
            $company->settings = ['brand' => ['color' => $color]];
            $rgb = array_map(fn ($c) => ($c = hexdec($c) / 255) <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, str_split(substr(Brand::ink($company), 1), 2));
            $this->assertGreaterThanOrEqual(4.5, 1.05 / (0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2] + 0.05), $color);
        }
        $this->assertSame('#1d4ed8', (fn () => Brand::ink(tap($company, fn ($c) => $c->settings = ['brand' => ['color' => '#1d4ed8']])))());
    }
}
