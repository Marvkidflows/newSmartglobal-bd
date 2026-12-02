<?php
// LOCATION: app/Services/Forms/FormMediaService.php   (NEW — Central Form Management System)
// Flyer / banner library. Public marketing images (unlike applicant documents). Nothing is ever deleted: replacing an image means picking another one
// for the form (the old one stays in the library); "archive" only hides an unused image from the picker. Management's originals can be imported
// without a developer: `php artisan registration:import-flyers`.

namespace App\Services\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormMedia;
use App\Models\User;
use App\Support\DiskWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormMediaService
{
    private const SIGNATURES = ['jpg' => "\xFF\xD8\xFF", 'jpeg' => "\xFF\xD8\xFF", 'png' => "\x89PNG\r\n\x1a\n", 'webp' => 'RIFF'];

    public function upload(UploadedFile $file, ?User $actor, array $meta = []): RegistrationFormMedia
    {
        $types = (array) config('forms.media.types');
        $ext   = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));
        $fail  = fn (string $m) => throw ValidationException::withMessages(['file' => $m]);

        if (! $file->isValid())                  { $fail('The upload failed. Please try again.'); }
        if (! isset($types[$ext]))               { $fail('Allowed image types: ' . implode(', ', array_keys($types)) . '.'); }
        $size = (int) $file->getSize();
        if ($size <= 0)                          { $fail('The file is empty.'); }
        if ($size > (int) config('forms.media.max_kb') * 1024) { $fail('The image is larger than ' . config('forms.media.max_kb') . ' KB.'); }
        $head = (string) @file_get_contents($file->getRealPath(), false, null, 0, 12);
        if (! str_starts_with($head, self::SIGNATURES[$ext]) || ($ext === 'webp' && substr($head, 8, 4) !== 'WEBP')) { $fail('The file content is not a valid image of that type.'); }

        $sha = hash_file('sha256', $file->getRealPath());
        if ($existing = RegistrationFormMedia::where('sha256', $sha)->whereNull('archived_at')->first()) {
            return $existing;   // the same image is already in the library
        }

        $dims = @getimagesize($file->getRealPath()) ?: [null, null];
        return $this->persist($file->getRealPath(), $ext, $types[$ext], $sha, (string) $file->getClientOriginalName(), $size, $dims, $actor, $meta, false);
    }

    /** @return array{imported:int, skipped:int, missing:array<int,string>} */
    public function importOriginals(string $dir): array
    {
        $manifest = $dir . '/flyers.json';
        $result = ['imported' => 0, 'skipped' => 0, 'missing' => []];
        if (! is_file($manifest)) {
            throw new \RuntimeException("Manifest not found: {$manifest}");
        }
        $items = json_decode((string) file_get_contents($manifest), true);
        $types = (array) config('forms.media.types');

        foreach ((array) $items as $item) {
            $file = $dir . '/' . ($item['file'] ?? '');
            if (! is_file($file)) { $result['missing'][] = (string) ($item['file'] ?? '?'); continue; }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $sha = hash_file('sha256', $file);
            if (! isset($types[$ext])) { $result['missing'][] = $item['file'] . ' (unsupported type)'; continue; }
            if (RegistrationFormMedia::where('sha256', $sha)->exists()) { $result['skipped']++; continue; }

            $dims = @getimagesize($file) ?: [null, null];
            $this->persist($file, $ext, $types[$ext], $sha, basename($file), (int) filesize($file), $dims, null, [
                'name' => $item['name'] ?? basename($file), 'kind' => $item['kind'] ?? 'flyer', 'alt_text' => $item['alt_text'] ?? null, 'source_note' => $item['source_note'] ?? null,
            ], true);
            $result['imported']++;
        }

        return $result;
    }

    public function update(RegistrationFormMedia $m, array $data): RegistrationFormMedia
    {
        $out = [];
        if (array_key_exists('name', $data))     { $out['name'] = mb_substr(FormRuntime::text((string) $data['name']), 0, 160) ?: $m->name; }
        if (array_key_exists('alt_text', $data)) { $out['alt_text'] = mb_substr(FormRuntime::text((string) ($data['alt_text'] ?? '')), 0, 255) ?: null; }
        if (array_key_exists('kind', $data))     {
            if (! in_array($data['kind'], (array) config('forms.media.kinds'), true)) { throw ValidationException::withMessages(['kind' => 'Unknown image kind.']); }
            $out['kind'] = $data['kind'];
        }
        $m->update($out);

        return $m->fresh();
    }

    public function archive(RegistrationFormMedia $m): RegistrationFormMedia
    {
        if (RegistrationForm::where('flyer_media_id', $m->id)->orWhere('banner_media_id', $m->id)->exists()) {
            abort(409, 'This image is used by a form. Pick another image for that form first.');
        }
        $m->update(['archived_at' => now()]);

        return $m->fresh();
    }

    private function persist(string $realPath, string $ext, string $mime, string $sha, string $originalName, int $size, array $dims, ?User $actor, array $meta, bool $original): RegistrationFormMedia
    {
        StorageHealth::assertUsable('media');   // production without Cloudinary: refuse (503); never a silent local fallback

        $disk = (string) config('forms.media.disk');
        $path = 'registration-forms/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $ext;
        $why = null; $error = null; $in = null;
        try {
            $in = fopen($realPath, 'rb');
            if ($in === false || ! DiskWriter::put($disk, $path, $in)) {
                $why = 'write returned false';
            } elseif (hash('sha256', (string) Storage::disk($disk)->get($path)) !== $sha) {
                $why = 'object did not read back intact';
            }
        } catch (\Throwable $e) {
            $why = 'storage error'; $error = $e;
        } finally {
            if (is_resource($in)) { fclose($in); }
        }
        if ($why !== null) {
            try { Storage::disk($disk)->delete($path); } catch (\Throwable) {}
            Log::error('Registration flyer/banner storage FAILED: ' . $why, ['disk' => $disk, 'exception' => $error ? get_class($error) : null, 'detail' => $error ? StorageHealth::redact($error->getMessage()) : null]);
            throw new StorageUnavailableException();
        }

        $kind = in_array($meta['kind'] ?? 'flyer', (array) config('forms.media.kinds'), true) ? ($meta['kind'] ?? 'flyer') : 'flyer';

        return RegistrationFormMedia::create([
            'name' => mb_substr(FormRuntime::text((string) ($meta['name'] ?? pathinfo($originalName, PATHINFO_FILENAME))), 0, 160) ?: 'Image',
            'original_name' => mb_substr($originalName, 0, 255), 'mime' => $mime, 'size_bytes' => $size, 'sha256' => $sha, 'disk' => $disk, 'path' => $path,
            'width' => $dims[0] ?? null, 'height' => $dims[1] ?? null,
            'alt_text' => isset($meta['alt_text']) ? mb_substr(FormRuntime::text((string) $meta['alt_text']), 0, 255) : null,
            'kind' => $kind, 'is_original' => $original, 'source_note' => $meta['source_note'] ?? null, 'uploaded_by' => $actor?->id,
        ]);
    }
}
