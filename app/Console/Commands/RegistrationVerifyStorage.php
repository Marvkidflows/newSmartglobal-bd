<?php
// LOCATION: app/Console/Commands/RegistrationVerifyStorage.php   (NEW — Central Form Management System)
//
//   php artisan registration:verify-storage                # configuration + live write / read-back / SHA-256 / delete on the document and flyer disks
//   php artisan registration:verify-storage --allow-local # LOCAL TESTING ONLY: accept a non-Cloudinary disk (never use on staging/production)
//   php artisan registration:verify-storage --check-rows   # also confirms every stored applicant document still exists and matches its SHA-256
//
// Run it on EVERY deploy (it exits non-zero when registration storage is misconfigured, so it can gate a release) and on staging before pointing
// FORM_APPLICATION_DISK / FORM_MEDIA_DISK at Cloudinary. It writes a throw-away object under "_verify/", reads it back through the SAME code path
// the application uses (encrypt -> put -> get -> decrypt -> SHA-256), deletes it and confirms it is gone. It never touches a real document and never
// prints a secret (only whether CLOUDINARY_URL is set). The workspace shows the same result as a banner (GET /api/registration/forms-storage-health).

namespace App\Console\Commands;

use App\Models\RegistrationFormFile;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\StorageHealth;
use Illuminate\Console\Command;

class RegistrationVerifyStorage extends Command
{
    protected $signature = 'registration:verify-storage {--check-rows : verify every stored applicant document} {--limit=200 : max rows for --check-rows} {--allow-local : LOCAL TESTING ONLY — accept a non-Cloudinary disk}';
    protected $description = 'Prove registration file storage (Cloudinary) is configured and that files can be written, read back intact and deleted.';

    public function handle(FormFileStore $store): int
    {
        $report = StorageHealth::report(true, true, (bool) $this->option('allow-local'));
        $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [$c['label'], $c['ok'] ? 'PASS' : 'FAIL', $c['detail']], $report['checks']));

        $failed = ! $report['ok'];
        if ($this->option('check-rows') && ! $this->checkRows($store)) { $failed = true; }

        $failed ? $this->error('FAILED: registration uploads are NOT safe to use until this is fixed.') : $this->info('All checks passed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkRows(FormFileStore $store): bool
    {
        $ok = true; $n = 0; $bad = 0;
        RegistrationFormFile::orderBy('id')->limit((int) $this->option('limit'))->get()->each(function ($f) use ($store, &$ok, &$n, &$bad) {
            $n++;
            if ($store->readBack($f->disk, $f->path, (bool) $f->encrypted) !== $f->sha256) {
                $bad++; $ok = false; $this->error("file #{$f->id} (submission {$f->submission_id}) on '{$f->disk}' is missing or does not match its SHA-256");
            }
        });
        $this->line("Checked {$n} stored document(s): " . ($bad === 0 ? 'all present and intact.' : "{$bad} problem(s)."));

        return $ok;
    }
}
