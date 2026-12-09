<?php

namespace App\Family;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class Photos
{
    private static function invalid(string $message = 'Upload a valid JPEG, PNG, or WebP photo.'): never
    {
        throw ValidationException::withMessages(['photo' => $message]);
    }

    public static function stage(UploadedFile $file, int $actor): array
    {
        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        $mime = $file->getMimeType();
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (! $info || ! isset($extensions[$mime]) || $mime !== ($info['mime'] ?? null) || min($info[0], $info[1]) < 1) {
            self::invalid();
        }
        if (config('family.max_photo_pixels') < $info[0] * $info[1]) {
            self::invalid('This photo is too large after decoding. Use a smaller image.');
        }
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
        };
        if (! $image) {
            self::invalid('This photo could not be decoded.');
        }
        if ($mime === 'image/jpeg') {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
            }
            $rotation = match ($orientation) {
                3 => 180, 6, 7 => -90, 5, 8 => 90, default => 0
            };
            if ($rotation !== 0) {
                $image = imagerotate($image, $rotation, 0);
                if (! $image) {
                    self::invalid('This photo could not be oriented for display.');
                }
            }
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = min(1, 512 / max($width, $height));
        $thumbWidth = max(1, (int) round($width * $ratio));
        $thumbHeight = max(1, (int) round($height * $ratio));
        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagefill($thumb, 0, 0, imagecolorallocatealpha($thumb, 0, 0, 0, 127));
        if (! imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height)) {
            self::invalid('A thumbnail could not be prepared for this photo.');
        }
        ob_start();
        try {
            $ok = imagewebp($thumb, null, 84);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $ok || ! is_string($bytes) || ! str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WEBP') {
            self::invalid('A thumbnail could not be saved. Please try a different photo.');
        }
        $id = (string) Str::ulid();
        $disk = (string) config('family.media_disk');
        $store = Storage::disk($disk);
        $object = "family/$id/original.".$extensions[$mime];
        $preview = "family/$id/card.webp";
        try {
            if (! $store->putFileAs("family/$id", $file, 'original.'.$extensions[$mime], 'private') || ! $store->put($preview, $bytes, 'private')) {
                throw new RuntimeException('Private photo storage failed.');
            }
            DB::transaction(function () use ($id, $actor, $disk, $object, $preview, $file, $mime, $width, $height) {
                People::actor($actor, 'family-edit');
                DB::table('media')->insert([
                    'id' => $id, 'person_id' => null, 'disk' => $disk, 'object_key' => $object,
                    'thumbnail_key' => $preview, 'original_filename' => Str::limit(basename($file->getClientOriginalName()), 240, ''),
                    'detected_mime' => $mime, 'byte_size' => $file->getSize(), 'width' => $width,
                    'height' => $height, 'status' => 'ready', 'uploaded_by' => $actor,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        } catch (Throwable $error) {
            // A private object write is not undone by database rollback.
            self::cleanup($disk, [$object, $preview]);
            throw $error;
        }

        return ['id' => $id, 'url' => route('media.show', $id, false)];
    }

    private static function cleanup(string $disk, array $keys): void
    {
        try {
            if (! Storage::disk($disk)->delete($keys)) {
                report(new RuntimeException('Private disk cleanup did not complete.'));
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    // Caller must hold the person lock (or have just inserted the person).
    public static function attachLocked(string $person, string $photo, int $actor, bool $bump = true): void
    {
        $media = DB::table('media')->where('id', $photo)->lockForUpdate()->first();
        if (! $media || $media->status !== 'ready' || $media->person_id !== null || (int) $media->uploaded_by !== $actor) {
            throw ValidationException::withMessages(['photo_id' => 'Choose a ready photo from your own current upload.']);
        }
        DB::table('media')->where('id', $photo)->update(['person_id' => $person, 'updated_at' => now()]);
        $q = DB::table('persons')->where('id', $person);
        $attrs = ['profile_media_id' => $photo, 'updated_by' => $actor, 'updated_at' => now()];
        $bump ? $q->increment('lock_version', 1, $attrs) : $q->update($attrs);
        Audit::write($actor, 'photo.attached', 'media', $photo, [$person]);
    }

    public static function choose(string $person, string $photo, int $actor): void
    {
        DB::transaction(function () use ($person, $photo, $actor) {
            People::actor($actor, 'family-edit');
            People::require($person, false, true);
            $media = DB::table('media')->where('id', $photo)->where('person_id', $person)->where('status', 'ready')->lockForUpdate()->first();
            if (! $media) {
                throw ValidationException::withMessages(['photo_id' => 'Choose an attached photo for this member.']);
            }
            DB::table('persons')->where('id', $person)->increment('lock_version', 1, ['profile_media_id' => $photo, 'updated_by' => $actor, 'updated_at' => now()]);
            Audit::write($actor, 'photo.selected', 'media', $photo, [$person]);
        }, 3);
    }

    public static function remove(string $photo, int $actor): void
    {
        DB::transaction(function () use ($photo, $actor) {
            People::actor($actor, 'family-edit');
            $first = DB::table('media')->where('id', $photo)->first();
            abort_unless($first, 404);
            if ($first->person_id !== null) {
                People::require($first->person_id, false, true);
            }
            $row = DB::table('media')->where('id', $photo)->lockForUpdate()->first();
            abort_unless($row && $row->person_id === $first->person_id && ($row->person_id !== null || (int) $row->uploaded_by === $actor), 404);
            if ($row->person_id !== null) {
                DB::table('persons')->where('id', $row->person_id)->where('profile_media_id', $photo)
                    ->increment('lock_version', 1, ['profile_media_id' => null, 'updated_by' => $actor, 'updated_at' => now()]);
                Audit::write($actor, 'photo.removed', 'media', $photo, [$row->person_id]);
            }
            self::discard($row);
        }, 3);
    }

    public static function discard(object $media): void
    {
        DB::table('media')->where('id', $media->id)->delete();
        DB::afterCommit(fn () => self::cleanup($media->disk, [$media->object_key, $media->thumbnail_key]));
    }

    public static function summary(object $row): array
    {
        return ['id' => $row->id, 'personId' => $row->person_id, 'url' => route('media.show', $row->id, false),
            'filename' => $row->original_filename, 'caption' => $row->caption, 'width' => (int) $row->width,
            'height' => (int) $row->height, 'status' => $row->status];
    }
}
