<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ConditionPhoto;
use App\Models\ConditionReport;
use App\Models\Move;
use App\Models\Vehicle;
use App\Services\Pdf;
use App\Services\PrivateFiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Condition of the customer's car or bike at pickup and at delivery. */
class ConditionController extends Controller
{
    private const PHOTOS = 20;

    private function mine(ConditionReport $report): ConditionReport
    {
        $this->allow($report->move->lead);

        return $report;
    }

    private function details(Request $request): array
    {
        $request->merge(['reg_number' => Vehicle::plate($request->string('reg_number')->value()) ?: null]);

        return $request->validate(['kind' => 'required|in:car,bike', 'model' => 'required|string|max:80', 'reg_number' => 'nullable|string|max:15', 'colour' => 'nullable|string|max:30'], ['model.required' => 'Fill in the make and model.']);
    }

    public function store(Request $request, Move $move): RedirectResponse
    {
        $lead = $this->allow($move->lead);
        $report = ConditionReport::create([...$this->details($request), 'move_id' => $move->id]);
        $lead->log('job', "Condition report started for {$report->auditName()}");

        return redirect("/condition/{$report->id}");
    }

    public function show(ConditionReport $report): Response
    {
        $move = $this->mine($report)->move;

        return Inertia::render('Operations/Condition', [
            'report' => $report->load('photos:id,condition_report_id,stage')->makeHidden('move'), 'job' => $move->only('id', 'number', 'status'), 'customer' => $move->lead->name, 'locked' => $this->locked($report, 'pickup'),
            'checklist' => ConditionReport::CHECKLIST[$report->kind], 'states' => ConditionReport::STATES, 'fuel' => ConditionReport::FUEL, 'worse' => $report->newDamage(),
        ]);
    }

    /** After delivery is written down, the pickup part is evidence. Only a manager may still change it. */
    private function locked(ConditionReport $report, string $stage): bool
    {
        return $stage === 'pickup' && $report->delivery_at !== null && ! auth()->user()->seesAll();
    }

    public function update(Request $request, ConditionReport $report): RedirectResponse
    {
        abort_if($this->locked($this->mine($report), 'pickup'), 403, 'Only a manager can change this after delivery.');
        $data = $this->details($request);
        if ($data['kind'] !== $report->kind && ($report->pickup || $report->delivery)) {
            throw ValidationException::withMessages(['kind' => 'The checklist is already filled in, so this cannot change.']);
        }
        $report->update($data);
        AuditLog::record('changed condition report on', $report->move, null, "{$report->move->number}: {$report->auditName()}");

        return back()->with('success', 'Saved.');
    }

    public function stage(Request $request, ConditionReport $report, string $stage): RedirectResponse
    {
        abort_if($this->locked($this->mine($report), $stage), 403, 'Only a manager can change the pickup part after delivery.');
        $data = $request->validate([
            'checks' => 'required|array', ...collect(ConditionReport::CHECKLIST[$report->kind])->mapWithKeys(fn ($l, $k) => ["checks.{$k}" => ['required', Rule::in(array_keys(ConditionReport::STATES))]])->all(),
            'odometer' => 'required|integer|between:0,9999999', 'fuel' => ['required', Rule::in(array_keys(ConditionReport::FUEL))], 'damage' => 'nullable|string|max:3000', 'person' => 'required|string|max:120',
        ], ['checks.*.required' => 'Answer every line of the checklist.', 'odometer.required' => 'Fill in the odometer reading.', 'fuel.required' => 'Choose the fuel level.', 'person.required' => 'Write who was there from the customer\'s side.']);
        DB::transaction(function () use ($report, $stage, $data) {
            $report = ConditionReport::lockForUpdate()->findOrFail($report->id);
            if ($stage === 'delivery' && ! $report->pickup_at) {
                throw ValidationException::withMessages(['checks' => 'Fill in the pickup part first.']);
            }
            if ($stage === 'delivery' && $data['odometer'] < ($report->pickup['odometer'] ?? 0)) {
                throw ValidationException::withMessages(['odometer' => "This is less than the {$report->pickup['odometer']} km at pickup."]);
            }
            $first = ! $report->{$stage.'_at'};
            $checks = array_intersect_key($data['checks'], ConditionReport::CHECKLIST[$report->kind]);
            $report->update([$stage => [...$data, 'odometer' => (int) $data['odometer'], 'checks' => $checks], $stage.'_by' => auth()->id(), ...($first ? [$stage.'_at' => now()] : [])]);
            if ($first) {
                $report->move->lead->log('job', "Condition of {$report->auditName()} written down at {$stage}".($stage === 'delivery' && $report->newDamage() ? ': new damage' : ''));
            }
            AuditLog::record("saved {$stage} condition on", $report->move, null, "{$report->move->number}: {$report->auditName()}");
        });

        return back()->with('success', $stage === 'pickup' ? 'Pickup condition saved.' : 'Delivery condition saved.');
    }

    public function photos(Request $request, ConditionReport $report, string $stage): RedirectResponse
    {
        abort_if($this->locked($this->mine($report), $stage), 403, 'Only a manager can change the pickup part after delivery.');
        $request->validate(['files' => 'required|array|max:10', 'files.*' => PrivateFiles::PHOTO], ['files.*.mimetypes' => 'Use JPG or PNG photos.', 'files.max' => 'Add up to 10 photos at a time.']);
        if (ConditionPhoto::where(['condition_report_id' => $report->id, 'stage' => $stage])->count() + count($request->file('files')) > self::PHOTOS) {
            throw ValidationException::withMessages(['files' => 'Up to '.self::PHOTOS.' photos fit here. Remove some first.']);
        }
        foreach ($request->file('files') as $file) {
            ConditionPhoto::create(['condition_report_id' => $report->id, 'stage' => $stage, 'user_id' => auth()->id(), 'path' => PrivateFiles::keep($file, "jobs/{$report->move_id}/condition", 1600)['path']]);
        }

        return back()->with('success', 'Photos added.');
    }

    /** Looked up by hand: a page shows many photos, and each one would otherwise fill a line in the activity log. */
    public function photo(int $id): StreamedResponse
    {
        $photo = ConditionPhoto::findOrFail($id);
        $this->mine($photo->report);

        return PrivateFiles::send($photo->path, "photo-{$photo->id}.jpg", 'image/jpeg');
    }

    public function deletePhoto(ConditionPhoto $photo): RedirectResponse
    {
        abort_if($this->locked($this->mine($photo->report), $photo->stage), 403, 'Only a manager can change the pickup part after delivery.');
        $photo->delete();
        PrivateFiles::forget($photo->path);
        AuditLog::record("removed a {$photo->stage} photo from", $photo->report->move, null, "{$photo->report->move->number}: {$photo->report->auditName()}");

        return back();
    }

    public function destroy(ConditionReport $report): RedirectResponse
    {
        $move = $this->mine($report)->move;
        abort_if($report->pickup_at && ! auth()->user()->seesAll(), 403, 'Only a manager can delete a filled-in report.');
        $files = $report->photos()->pluck('path');
        $report->delete();
        $files->each(fn ($path) => PrivateFiles::forget($path));
        AuditLog::record('deleted condition report of', $move, null, "{$move->number}: {$report->auditName()}");

        return redirect("/jobs/{$move->id}")->with('success', 'Condition report deleted.');
    }

    public function pdf(ConditionReport $report): HttpResponse
    {
        $move = $this->mine($report)->move;
        $pictures = $report->photos()->orderBy('id')->get()->groupBy('stage')->map(fn ($list) => $list->map(fn ($p) => self::small($p->path))->filter()->values());

        return Pdf::response('pdf.condition', ['report' => $report, 'job' => $move->load('lead'), 'pictures' => $pictures, 'worse' => $report->newDamage(), 'title' => "Condition report {$move->number} {$report->reg_number}"]);
    }

    /** Small copies, so a report with 40 photos can still be sent on WhatsApp. */
    private static function small(string $path): ?string
    {
        $picture = Storage::disk('local')->exists($path) ? @imagecreatefromstring(Storage::disk('local')->get($path)) : false;
        if (! $picture) {
            return null;
        }
        if (imagesx($picture) > 640) {
            $picture = imagescale($picture, 640);
        }
        ob_start();
        imagejpeg($picture, null, 75);

        return 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
    }
}
