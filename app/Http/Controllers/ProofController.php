<?php

namespace App\Http\Controllers;

use App\Models\DeliveryProof;
use App\Models\JobPhoto;
use App\Models\Move;
use App\Services\JobPhotos;
use App\Services\Moving;
use App\Services\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Delivery proof and the photos of a job. */
class ProofController extends Controller
{
    public const RULES = ['receiver_name' => 'required|string|min:2|max:100', 'relation' => 'required|in:self,family,friend,staff,other', 'place' => 'nullable|string|max:200', 'remarks' => 'nullable|string|max:2000'];

    public const MESSAGES = ['receiver_name.*' => 'Write the full name of the receiver.', 'signature.*' => 'The receiver has to sign in the box.', 'paper.*' => 'Add a photo of the signed paper.'];

    /** Saves the proof once and marks the job as delivered. $signature is null when the paper was signed instead. */
    public static function keep(Move $move, array $data, ?UploadedFile $signature, ?string $by, ?UploadedFile $paper = null): DeliveryProof
    {
        $key = $data['key'] ?? null;
        $path = $signature ? JobPhotos::store($move, $signature, 900) : null;
        if ($path && self::isEmpty($path)) {
            Storage::disk('local')->delete($path);
            throw ValidationException::withMessages(['signature' => self::MESSAGES['signature.*']]);
        }
        try {
            $proof = DB::transaction(function () use ($move, $data, $path, $by, $key, $paper) {
                $items = $move->packingItems()->get();
                $proof = DeliveryProof::create([...collect($data)->only(['receiver_name', 'relation', 'place', 'remarks', 'signed_at'])->all(), 'move_id' => $move->id, 'signature_path' => $path, 'taken_by' => $by,
                    'user_id' => auth()->id(), 'ip' => request()->ip(), 'client_key' => $key, 'packages' => $items->map(fn ($p) => $p->only('position', 'contents', 'qty', 'delivered'))->all()]);
                if ($paper) {
                    JobPhotos::add($move, $paper, ['stage' => 'paper', 'source' => 'staff', 'note' => 'Signed delivery paper', 'delivery_proof_id' => $proof->id]);
                }
                // From now on these photos belong to the signed proof and cannot be removed.
                JobPhoto::where(['move_id' => $move->id, 'stage' => 'delivery'])->update(['delivery_proof_id' => $proof->id]);
                $move->lead->log('job', "Delivery of {$move->number} signed by {$proof->receiver_name}".($by ? " ({$by})" : ''));

                return $proof;
            });
        } catch (UniqueConstraintViolationException) {
            $path && Storage::disk('local')->delete($path);
            $proof = DeliveryProof::where('move_id', $move->id)->firstOrFail();
            abort_unless($key && $proof->client_key === $key, 409, 'This delivery is already signed.');
        }
        if (! in_array($move->status, ['delivered', 'closed'], true)) {
            Moving::setStatus($move, 'delivered', $by ?? auth()->user()?->name);
        }

        return $proof;
    }

    /** A signature needs some ink. */
    private static function isEmpty(string $path): bool
    {
        $image = imagecreatefromstring(Storage::disk('local')->get($path));
        $ink = 0;
        for ($x = 0, $w = imagesx($image); $x < $w; $x += 2) {
            for ($y = 0, $h = imagesy($image); $y < $h; $y += 2) {
                $c = imagecolorat($image, $x, $y);
                if ((($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255) < 380 && ++$ink > 25) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function render(DeliveryProof $proof): Response
    {
        $disk = Storage::disk('local');
        $file = fn (?string $path) => $path && $disk->exists($path) ? $disk->path($path) : null;

        return Pdf::response('pdf.proof', ['proof' => $proof, 'job' => $proof->move->load('lead'), 'signature' => $file($proof->signature_path), 'title' => 'Delivery proof '.$proof->move->number,
            'photos' => $proof->photos()->limit(8)->pluck('path')->map($file)->filter()]);
    }

    public function pdf(DeliveryProof $proof): Response
    {
        $this->allow($proof->move->lead);

        return self::render($proof);
    }

    /** The receiver signed on paper. */
    public function store(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        abort_if($move->status === 'cancelled', 409, 'This job is cancelled.');
        $data = $request->validate([...self::RULES, 'signed_at' => 'required|date|before_or_equal:now|'.self::DAY, 'paper' => ['required', ...explode('|', JobPhotos::RULE)]], self::MESSAGES);
        self::keep($move, $data, null, null, $request->file('paper'));

        return back()->with('success', 'Delivery proof saved.');
    }

    public function addPhotos(Request $request, Move $move): RedirectResponse
    {
        $this->allow($move->lead);
        $data = $request->validate(['stage' => ['required', Rule::in(['packing', 'loading', 'transit', 'delivery'])], 'photos' => 'required|array|max:10', 'photos.*' => JobPhotos::RULE], ['photos.*' => 'Add up to 10 photos in JPG or PNG format.']);
        abort_if($data['stage'] === 'delivery' && DeliveryProof::where('move_id', $move->id)->exists(), 409, 'The delivery is already signed, so no photo can be added to it.');
        foreach ($data['photos'] as $photo) {
            JobPhotos::add($move, $photo, ['stage' => $data['stage'], 'source' => 'staff']);
        }

        return back()->with('success', 'Photos added.');
    }

    public function photo(JobPhoto $photo): StreamedResponse
    {
        $this->allow($photo->move->lead);

        return Storage::disk('local')->response($photo->path, "photo-{$photo->id}.jpg", ['Content-Type' => 'image/jpeg']);
    }

    public function deletePhoto(JobPhoto $photo): RedirectResponse
    {
        $lead = $this->allow($photo->move->lead);
        abort_if($photo->delivery_proof_id, 409, 'This photo belongs to a signed delivery proof.');
        abort_if($photo->source !== 'staff' && ! auth()->user()->seesAll(), 403, 'Only a manager can remove photos from the crew or the customer.');
        $photo->delete();
        Storage::disk('local')->delete($photo->path);
        $lead->log('job', "Photo removed from {$photo->move->number}");

        return back();
    }
}
