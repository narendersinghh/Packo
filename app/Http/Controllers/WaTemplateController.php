<?php

namespace App\Http\Controllers;

use App\Models\Connection;
use App\Models\WaTemplate;
use App\Services\WhatsApp;
use App\Services\WhatsAppError;
use App\Services\WhatsAppTemplates;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WaTemplateController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Campaigns/Templates', ['connected' => WhatsApp::connected(), 'fields' => WaTemplate::FIELDS, 'synced_at' => WaTemplate::max('synced_at'),
            'templates' => WaTemplate::orderByRaw("status = 'APPROVED' desc")->orderBy('alias')->orderBy('name')->limit(500)->get()->map(fn (WaTemplate $t) => $t->toScreen())]);
    }

    public function sync(): RedirectResponse
    {
        $c = Connection::for('whats-app');
        if (! $c) {
            return back()->with('error', 'WhatsApp is not connected yet. An admin can connect it on the Connections page.');
        }
        try {
            $n = WhatsAppTemplates::sync($c);
        } catch (WhatsAppError $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $n === 1 ? '1 template is up to date.' : "{$n} templates are up to date.");
    }

    public function update(Request $request, WaTemplate $template): RedirectResponse
    {
        $format = $template->headerFormat();
        $types = ['image' => 'image/jpeg,image/png,image/webp', 'video' => 'video/mp4,video/3gpp', 'document' => 'application/pdf'][$format] ?? null;
        $data = $request->validate([
            'alias' => ['required', 'string', 'max:60', Rule::unique('wa_templates')->where('company_id', app(Tenant::class)->id())->ignore($template->id)],
            'map' => 'array|max:30', 'map.*.field' => ['nullable', Rule::in(array_keys(WaTemplate::FIELDS))], 'map.*.fallback' => 'nullable|string|max:200',
            'header' => $types ? "nullable|file|max:15360|mimetypes:{$types}" : 'prohibited',
        ], ['alias.unique' => 'Another template already has this name.', 'header.mimetypes' => 'Choose a '.(['image' => 'JPG or PNG picture', 'video' => 'MP4 video', 'document' => 'PDF'][$format] ?? 'file').'.']);
        $change = ['alias' => $data['alias'], 'map' => array_intersect_key($data['map'] ?? [], array_flip(array_column($template->slots(), 'key')))];
        if ($file = $request->file('header')) {
            $mime = $format === 'image' ? 'image/jpeg' : $file->getMimeType();
            $path = 'companies/'.app(Tenant::class)->id().'/whatsapp/templates/'.Str::random(40).'.'.WhatsApp::FILES[$mime];
            Storage::disk('local')->put($path, $format === 'image' ? AttachmentController::cleanImage($file) : $file->getContent());
            if ($template->header_path) {
                Storage::disk('local')->delete($template->header_path);
            }
            $change += ['header_path' => $path, 'header_mime' => $mime, 'header_name' => mb_substr(basename($file->getClientOriginalName()), 0, 190), 'header_media_id' => null, 'header_media_at' => null];
        }
        $template->update($change);

        return back()->with('success', 'Template saved.');
    }
}
