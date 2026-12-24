<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Lead;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $this->allow($lead);
        $request->validate(['files' => 'required|array|max:10', 'files.*' => 'file|max:15360|mimetypes:image/jpeg,image/png,image/webp,application/pdf'],
            ['files.max' => 'Add 10 files at a time at most.', 'files.*.max' => 'A file can be 15 MB at most.', 'files.*.mimetypes' => 'Only photos (JPG, PNG or WebP) and PDF files can be added.', 'files.*' => 'A file did not arrive. Try again.']);
        // All pictures are checked before the first one is saved, so an error never leaves half of them behind.
        $clean = array_map(fn ($file) => str_starts_with($file->getMimeType(), 'image/') ? self::cleanImage($file) : null, $request->file('files'));
        foreach ($request->file('files') as $i => $file) {
            $image = $clean[$i] !== null;
            $path = 'companies/'.app(Tenant::class)->id().'/leads/'.$lead->id.'/'.Str::random(40).($image ? '.jpg' : '.pdf');
            Storage::disk('local')->put($path, $clean[$i] ?? $file->getContent());
            $lead->attachments()->create([
                'user_id' => auth()->id(), 'name' => Str::limit(basename($file->getClientOriginalName()), 200, ''), 'path' => $path,
                'mime' => $image ? 'image/jpeg' : 'application/pdf', 'size' => Storage::disk('local')->size($path),
            ]);
        }
        $lead->log('file', count($request->file('files')).' file(s) added');

        return back()->with('success', 'Files added.');
    }

    /** Redrawing the picture shrinks it and removes hidden data such as the GPS position. */
    public static function cleanImage(UploadedFile $file, int $max = 2000, bool $png = false): string
    {
        // Phones take photos of 50 megapixels and more. Opened, each pixel needs 4 bytes.
        ini_set('memory_limit', '512M');
        [$w, $h] = @getimagesize($file->getRealPath()) ?: [0, 0];
        if (! $w || $w * $h > 60_000_000 || ! ($source = @imagecreatefromstring($file->getContent()))) {
            throw ValidationException::withMessages([$png ? 'logo' : 'files' => $png ? 'This picture could not be read. Try a PNG or JPG.' : 'One of the pictures could not be read.']);
        }
        $turn = match ((int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0
        };
        $scale = min(1, $max / max($w, $h));
        [$nw, $nh] = [max(1, (int) ($w * $scale)), max(1, (int) ($h * $scale))];
        $target = imagecreatetruecolor($nw, $nh);
        // A logo keeps its see-through background; photos get a white one and become small JPEGs.
        imagealphablending($target, ! $png);
        imagesavealpha($target, $png);
        imagefill($target, 0, 0, $png ? imagecolorallocatealpha($target, 255, 255, 255, 127) : imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);
        unset($source);
        // Turned after it was made small: turning the large picture would need the memory twice.
        if ($turn) {
            $target = imagerotate($target, $turn, 0);
            imagesavealpha($target, $png);
        }
        ob_start();
        $png ? imagepng($target, null, 9) : imagejpeg($target, null, 82);

        return ob_get_clean();
    }

    public function show(Attachment $attachment): StreamedResponse
    {
        $this->allow($attachment->lead);

        return Storage::disk('local')->response($attachment->path, $attachment->name, ['Content-Type' => $attachment->mime],
            $attachment->mime === 'image/jpeg' ? 'inline' : 'attachment');
    }

    public function destroy(Attachment $attachment): RedirectResponse
    {
        $lead = $this->allow($attachment->lead);
        Storage::disk('local')->delete($attachment->path);
        $attachment->delete();
        $lead->log('file', "File {$attachment->name} removed");

        return back();
    }
}
