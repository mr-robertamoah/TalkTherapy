<?php

namespace App\Services;

use App\DTOs\FileUploadDTO;
use App\Models\Counsellor;
use App\Models\File;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileService extends Service
{
    // SCRUM-506 (defence in depth): the stored file's extension comes only from this list, keyed by
    // the server-detected MIME type -- never the client's file name or claimed type. Anything else is
    // stored as .bin, so a file that slipped past validation can never land as .html/.svg/.php/.js/.xml
    // and be served as a page from the app's own origin.
    public const STORED_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/webm' => 'webm',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
    ];

    public const FALLBACK_EXTENSION = 'bin';

    public static function storedExtensionFor(UploadedFile $file): string
    {
        return self::STORED_EXTENSIONS[$file->getMimeType()] ?? self::FALLBACK_EXTENSION;
    }

    // The MIME recorded in files.mime: the detected type, except that finfo can't tell an audio-only WebM
    // (a chat voice note from MediaRecorder) from a video one -- both read as video/webm. When the client
    // says audio/webm we keep that, so the voice note still renders as an audio player. Either value is
    // only used to pick <img>/<video>/<audio>; the stored extension and serving type stay detection-based.
    public static function recordedMimeFor(UploadedFile $file): string
    {
        $detected = $file->getMimeType();

        if ($detected === 'video/webm' && $file->getClientMimeType() === 'audio/webm') {
            return 'audio/webm';
        }

        return $detected;
    }

    public function uploadFile(FileUploadDTO $fileUploadDTO)
    {
        if (is_null($fileUploadDTO->file)) {
            return null;
        }

        $disk = $fileUploadDTO->disk ?: config('filesystems.default');

        $data = [];
        // SCRUM-506: the detected type, never the client's claim (which the UI uses to pick img/video/audio).
        $data['mime'] = self::recordedMimeFor($fileUploadDTO->file);
        $data['size'] = $fileUploadDTO->file->getSize();
        $data['storage'] = $disk;
        $data['path'] = $fileUploadDTO->path;

        // Same random 40-character name put() would give it (hashName()), but our own extension.
        $result = Storage::disk($disk)->putFileAs(
            $fileUploadDTO->path ?? '',
            $fileUploadDTO->file,
            Str::random(40).'.'.self::storedExtensionFor($fileUploadDTO->file),
        );

        $data['name'] = str_replace(strlen($data['path']) ? $data['path'].'/' : '', '', $result);

        return $data;
    }

    private function getNameOfFile(UploadedFile $file)
    {
        return sha1($file->getClientOriginalName());
    }

    public function saveFile(User|Counsellor $addedby, array $data): File
    {
        $file = $addedby->addedFiles()->create($data);

        return $file;
    }

    // False, keeping the row, when the stored blob couldn't be deleted (SCRUM-362) -- deleting the
    // row anyway would orphan a blob nothing points at.
    public function deleteFile(?File $file): bool
    {
        if (is_null($file)) {
            return false;
        }

        if (! Storage::disk($file->storage)->delete($file->diskPath())) {
            return false;
        }

        return (bool) $file->delete();
    }
}
