<?php

namespace App\Services;

use App\Http\Controllers\AttachmentController;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bills, vehicle papers and photos. They are kept outside the web folder and only sent after a permission check. */
class PrivateFiles
{
    public const RULE = 'file|max:15360|mimetypes:image/jpeg,image/png,image/webp,application/pdf';

    public const PHOTO = 'file|max:15360|mimetypes:image/jpeg,image/png,image/webp';

    /** @return array{path: string, mime: string, file_name: string} */
    public static function keep(UploadedFile $file, string $folder, int $max = 2000): array
    {
        $image = str_starts_with((string) $file->getMimeType(), 'image/');
        $path = 'companies/'.app(Tenant::class)->company()->id."/{$folder}/".Str::random(40).($image ? '.jpg' : '.pdf');
        Storage::disk('local')->put($path, $image ? AttachmentController::cleanImage($file, $max) : $file->getContent());

        return ['path' => $path, 'mime' => $image ? 'image/jpeg' : 'application/pdf', 'file_name' => Str::limit(basename($file->getClientOriginalName()), 190, '')];
    }

    public static function send(?string $path, string $name, ?string $mime): StreamedResponse
    {
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, $name, ['Content-Type' => $mime], $mime === 'image/jpeg' ? 'inline' : 'attachment');
    }

    public static function forget(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }
}
