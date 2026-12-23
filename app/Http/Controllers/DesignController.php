<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DesignController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Design', ['brand' => Brand::settings(app(Tenant::class)->company()), 'fonts' => Brand::fonts()]);
    }

    public function save(Request $request): RedirectResponse
    {
        $color = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $data = $request->validate([
            'name' => 'required|string|max:120', 'logo' => 'nullable|file|max:4096|mimetypes:image/jpeg,image/png,image/webp', 'remove_logo' => 'boolean',
            'color' => $color, 'accent' => $color, 'menu' => $color, 'font' => ['required', Rule::in(Brand::fontKeys())], 'heading' => ['required', Rule::in(Brand::fontKeys())],
            'corners' => ['required', Rule::in(Brand::CORNERS)], 'look' => ['required', Rule::in(Brand::LOOKS)],
        ], ['*.regex' => 'Write the colour as # and 6 letters or digits, for example #1D4ED8.']);
        $company = app(Tenant::class)->company();
        $old = $company->logo_path;
        $path = $request->boolean('remove_logo') ? null : $old;
        if ($request->hasFile('logo')) {
            $path = "companies/{$company->id}/logo-".bin2hex(random_bytes(6)).'.png';
            Storage::disk('local')->put($path, AttachmentController::cleanImage($request->file('logo'), 480, true));
        }
        $brand = array_intersect_key($data, Brand::DEFAULTS);
        $company->update(['name' => $data['name'], 'logo_path' => $path, 'settings' => [...($company->settings ?? []), 'brand' => $brand]]);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete($old);
        }

        return back()->with('success', 'Your design is saved. Everyone in the team sees it now.');
    }
}
