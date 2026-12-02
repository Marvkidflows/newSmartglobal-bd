<?php
// LOCATION: app/Console/Commands/ApplicantDocumentsMigrateStorage.php
//
//   php artisan applicant:documents:migrate-storage --dry-run
//   php artisan applicant:documents:migrate-storage                (target = config applicant_documents.driver)
//   php artisan applicant:documents:migrate-storage --to=cloudinary
//
// Copies applicant documents that live on the OLD location (storage_driver = legacy_local, i.e. the first release's `local` disk) into the durable private
// store. For each document: read source -> write target -> READ BACK the target -> compare SHA-256 -> ONLY THEN point the row at the new location.
// The source file is NEVER deleted by this command; remove old files by hand only after you have checked the report. A failure leaves that row untouched.

namespace App\Console\Commands;

use App\Models\Applicant\ApplicantDocument;
use App\Services\Applicant\Storage\ApplicantDocumentStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ApplicantDocumentsMigrateStorage extends Command
{
    protected $signature = 'applicant:documents:migrate-storage {--to= : cloudinary|private (default: configured driver)} {--from=legacy_local : driver to migrate from} {--dry-run}';
    protected $description = 'Copy applicant documents to the durable private store with read-back verification (never deletes the source).';

    public function handle(ApplicantDocumentStorage $storage): int
    {
        $to = (string) ($this->option('to') ?: config('applicant_documents.driver'));
        $from = (string) $this->option('from');
        if ($to === $from) { $this->error('Source and target are the same.'); return self::FAILURE; }
        if ($to === 'cloudinary' && !\App\Services\Applicant\Storage\CloudinaryConfig::isConfigured()) { $this->error('Cloudinary is not configured; nothing was changed.'); return self::FAILURE; }
        if ($to === 'private' && app()->environment('production')) { $this->error('The private local driver may not be used in production; nothing was changed.'); return self::FAILURE; }
        $target = $storage->forDriver($to); $source = $storage->forDriver($from);
        $rows = ApplicantDocument::where('storage_driver', $from)->orderBy('id')->get();
        $this->info(count($rows) . " document(s) on [$from]; target [$to]" . ($this->option('dry-run') ? ' (dry run)' : ''));
        $ok = 0; $failed = 0; $missing = 0;

        foreach ($rows as $doc) {
            try {
                if (!$source->exists($doc->path)) { $missing++; $this->warn("#{$doc->id} {$doc->original_name}: source file is missing; left unchanged"); continue; }
                $bytes = $source->get($doc->path); $hash = hash('sha256', $bytes);
                if ($this->option('dry-run')) { $this->line("#{$doc->id} would migrate (" . strlen($bytes) . ' bytes)'); continue; }
                $tmp = tempnam(sys_get_temp_dir(), 'apl'); file_put_contents($tmp, $bytes);
                $key = 'applicant-documents/' . $doc->application_id . '/' . Str::uuid() . '.' . strtolower(pathinfo($doc->original_name, PATHINFO_EXTENSION) ?: 'bin');
                try {
                    $target->put($tmp, $key);
                    if (hash('sha256', $target->get($key)) !== $hash) { try { $target->delete($key); } catch (\Throwable) {} throw new \RuntimeException('read-back hash mismatch'); }
                } finally { @unlink($tmp); }
                $doc->forceFill(['path' => $key, 'storage_driver' => $to, 'sha256' => $hash])->save();   // switch only after verified retrieval
                $ok++;
            } catch (\Throwable $e) { $failed++; $this->error("#{$doc->id}: " . $e->getMessage() . ' — row left unchanged'); }
        }
        $this->info("migrated=$ok failed=$failed missing=$missing (source files were NOT deleted)");
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
