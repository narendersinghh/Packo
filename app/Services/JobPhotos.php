<?php

namespace App\Services;

use App\Http\Controllers\AttachmentController;
use App\Models\JobPhoto;
use App\Models\Move;
use App\Support\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class JobPhotos
{
    public const RULE = 'file|max:15360|mimetypes:image/jpeg,image/png,image/webp';

    /** Phones send a photo again when the answer got lost. The key makes sure it is kept once. */
    public static function add(Move $move, UploadedFile $file, array $data, ?string $key = null): JobPhoto
    {
        $same = fn () => $key ? JobPhoto::where(['move_id' => $move->id, 'client_key' => $key])->first() : null;
        if ($photo = $same()) {
            return $photo;
        }
        abort_if(JobPhoto::where('move_id', $move->id)->count() >= 400, 409, 'This job already has 400 photos.');
        $path = self::store($move, $file, 1600);
        try {
            return JobPhoto::create([...$data, 'move_id' => $move->id, 'path' => $path, 'size' => Storage::disk('local')->size($path), 'client_key' => $key]);
        } catch (UniqueConstraintViolationException) {
            Storage::disk('local')->delete($path);

            return $same();
        }
    }

    /** Redraws the picture, which also removes hidden data such as the place, and keeps it in the private folder. */
    public static function store(Move $move, UploadedFile $file, int $max): string
    {
        $path = 'companies/'.app(Tenant::class)->id().'/moves/'.$move->id.'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($path, AttachmentController::cleanImage($file, $max));

        return $path;
    }
}
