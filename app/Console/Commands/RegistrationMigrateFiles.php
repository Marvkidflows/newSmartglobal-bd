<?php
// LOCATION: app/Console/Commands/RegistrationMigrateFiles.php   (Central Form Management System — final correction pass, 2 Dec 2026)
//
// Moves existing Registration applicant documents to another storage target — in particular OFF the public 'cloudinary' disk and onto
// Cloudinary PRIVATE delivery ('cloudinary_private'). THREE SEPARATE OPERATIONS; the copy operation NEVER deletes an original:
//
//   php artisan registration:migrate-files --to=cloudinary_private --dry-run   # what would be copied (reads + verifies originals; writes nothing)
//   php artisan registration:migrate-files --to=cloudinary_private             # COPY + verify + repoint. Never deletes an original.
//   php artisan registration:migrate-files --reconcile                         # re-check tracking rows against the ACTUAL database + storage state
//   php artisan registration:migrate-files --report                            # copied / failed / verify_failed / needs_review / deleted (+ CSV)
//   php artisan registration:migrate-files --purge-originals --dry-run         # which originals WOULD be deleted (all checks, deletes nothing)
//   php artisan registration:migrate-files --purge-originals                   # SEPARATE, explicit: delete originals of reconciled records only
//
// Tracking statuses (registration_document_migrations.status):
//   failed           nothing committed: the record still points at the original (safe to re-run the copy)
//   copied           committed AND verified: the record points at a private copy that reads back with the recorded SHA-256 (purge-eligible)
//   verify_failed    the repoint COMMITTED but post-commit verification failed — purge is BLOCKED until --reconcile settles the real state
//   needs_review     the actual state matches neither original nor copy safely — nothing is changed automatically; purge is BLOCKED
//   purge_failed     copy fine, but the original was not (or not provably) deleted — purge may be retried
//   original_deleted the original was deleted and confirmed inaccessible
//
// COPY — per document; any failure before commit leaves the record AND the original exactly as they were:
//   1. read the original (decrypting if needed) and verify it against the recorded SHA-256;
//   2. deterministic target name (file id + SHA-256 + target). An object already there is reused only if it reads back with the right SHA-256.
//      If it is WRONG: never touched when any record references it (stop, original preserved); otherwise it is deleted and its absence confirmed
//      (else stop) — the real client uploads with overwrite=false, so a corrupt occupant would otherwise block the retry;
//   3. write, read back, verify SHA-256;
//   4. transaction (row locked): row still points at the original; update; FALSE (cancelled by an Eloquent event) = failure; refresh and
//      confirm; record the tracking row as copied. Failure here = nothing committed -> 'failed', unused copy removed if this run created it;
//   5. after commit: re-read the row AND read the copy back. Failure here does NOT mean "failed copy": the repoint is committed, so the tracking
//      row becomes 'verify_failed' (purge blocked) and nothing is removed — --reconcile resolves it.
// RECONCILE — inspects the ACTUAL record, copy and original (never trusts the tracking status):
//   record -> copy, copy verifies                -> 'copied'
//   record -> copy, copy bad, original verifies  -> record repointed BACK to the original (locked, checked) -> 'failed' (a normal retry redoes it)
//   record -> original                           -> 'failed'
//   anything else                                -> 'needs_review' (nothing changed)
//   The copy operation runs reconcile first, so re-running the copy repairs earlier inconsistent states.
// PURGE — only 'copied' / 'purge_failed' rows, and only after the same actual-state inspection passes (record -> recorded copy, copy reads back
//   with the recorded SHA-256, no record references the original). Then delete, confirm absence, and (if the old disk has public URLs) confirm the
//   old URL no longer answers (CDN cache -> 'purge_failed', re-run later). Retry-safe. A valid original is never deleted because of a status.
// No URL, signature, secret or document content is ever printed or logged.

namespace App\Console\Commands;

use App\Models\RegistrationDocumentMigration;
use App\Models\RegistrationFormFile;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\RegistrationDocumentDisk;
use App\Services\Forms\StorageHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RegistrationMigrateFiles extends Command
{
    protected $signature = 'registration:migrate-files
        {--to= : target disk name from config/filesystems.php, or cloudinary_private (copy operation)}
        {--dry-run : report only, change nothing}
        {--limit=0 : stop after N documents (0 = all)}
        {--reconcile : re-check every unfinished tracking row against the actual database and storage state}
        {--purge-originals : SEPARATE operation: delete originals of reconciled, verified records only}
        {--report : print the migration report and write it as CSV; changes nothing}';
    protected $description = 'Copy existing applicant documents to another storage target with full verification (never deletes); reconcile; purge originals only in a separate, verified operation.';

    public const PURGEABLE = ['copied', 'purge_failed'];
    public const UNSETTLED = ['failed', 'verify_failed', 'needs_review', 'copied', 'purge_failed'];

    private FormFileStore $store;
    private RegistrationDocumentDisk $docs;

    public function handle(FormFileStore $store): int
    {
        $this->store = $store;
        $this->docs  = $store->documents();

        $ops = array_filter([(string) $this->option('to') !== '', (bool) $this->option('reconcile'), (bool) $this->option('purge-originals'), (bool) $this->option('report')]);
        if (count($ops) !== 1) {
            $this->error('Choose exactly one operation: --to=<target> (copy), --reconcile, --purge-originals or --report.');
            return self::FAILURE;
        }
        if ($this->option('report'))          { return $this->report(); }
        if ($this->option('reconcile'))       { return $this->reconcileAll((bool) $this->option('dry-run')) ? self::SUCCESS : self::FAILURE; }
        if ($this->option('purge-originals')) { return $this->purgeAll((bool) $this->option('dry-run'), (int) $this->option('limit')); }
        return $this->copyAll();
    }

    // ═══ COPY (never deletes an original) ═══════════════════════════════════════════════════════════════════════════════════════════

    private function copyAll(): int
    {
        $to = (string) $this->option('to');
        $private = RegistrationDocumentDisk::isPrivate($to);
        if (! $private && StorageHealth::driverOf($to) === null) {
            $this->error('--to must name a disk defined in config/filesystems.php, or ' . RegistrationDocumentDisk::PRIVATE . '.');
            return self::FAILURE;
        }
        if ($private && (! \App\Services\Applicant\Storage\CloudinaryConfig::isConfigured() || $this->docs->client()->capabilityProblems() !== [])) {
            $this->error('Private Cloudinary delivery is not usable (CLOUDINARY_URL missing or SDK capability missing): nothing was changed.');
            return self::FAILURE;
        }
        if (! $private && config("filesystems.disks.$to.driver") === 'cloudinary' && ! config('filesystems.disks.cloudinary.url')) {
            $this->error('CLOUDINARY_URL is not set: nothing was changed.');
            return self::FAILURE;
        }
        if (! $this->option('dry-run') && $to === (string) config('forms.files.disk') && StorageHealth::configProblem('documents') !== null) {
            $this->error('Registration storage is misconfigured (' . StorageHealth::configProblem('documents') . '): nothing was changed. Run registration:verify-storage.');
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $settled = $this->reconcileAll($dry, true);   // a re-run first repairs earlier inconsistent states (verify_failed etc.)

        $encrypt = (bool) config('forms.files.encrypt');
        $limit = (int) $this->option('limit');
        $n = ['copied' => 0, 'would' => 0, 'failed' => 0, 'verify_failed' => 0];

        // chunkById re-queries by id, so changing the filtered column (disk) inside the loop is safe.
        RegistrationFormFile::where('disk', '!=', $to)->chunkById(50, function ($rows) use ($to, $encrypt, $dry, $limit, &$n) {
            foreach ($rows as $f) {
                if ($limit > 0 && ($n['copied'] + $n['would'] + $n['failed'] + $n['verify_failed']) >= $limit) { return false; }
                [$fromDisk, $fromPath, $sha] = [$f->disk, $f->path, (string) $f->sha256];
                try {
                    $outcome = $this->copyOne($f, $to, $encrypt, $dry);
                } catch (\Throwable $e) {   // only reached for failures BEFORE commit: nothing changed
                    $n['failed']++;
                    $why = $this->safe($e);
                    $this->error("FAILED  #{$f->id}: {$why} — record unchanged, original preserved at {$fromDisk}; safe to re-run");
                    if (! $dry) { $this->track($f->id, $fromDisk, $fromPath, $sha, 'failed', $why); }
                    continue;
                }
                if ($outcome === 'dry')           { $n['would']++;  $this->line("would copy #{$f->id} {$fromDisk} -> {$to} (original verified)"); }
                elseif ($outcome === 'copied')    { $n['copied']++; $this->info("copied  #{$f->id} {$fromDisk} -> {$to} (verified; record repointed; original preserved)"); }
                else                              { $n['verify_failed']++; $this->error("VERIFY FAILED #{$f->id}: the repoint committed but post-commit verification failed — original preserved; purge blocked; run --reconcile"); }
            }
        });

        $this->newLine();
        $this->line($dry
            ? "Dry run: would copy {$n['would']}, failed {$n['failed']}. Nothing was changed."
            : "Copied {$n['copied']}, failed {$n['failed']}, verify_failed {$n['verify_failed']}. No original was deleted (originals are only removed by the separate --purge-originals operation).");
        return ($n['failed'] === 0 && $n['verify_failed'] === 0 && $settled) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return 'dry'|'copied'|'verify_failed'
     * @throws \Throwable only for failures BEFORE the repoint committed (record + original untouched)
     */
    private function copyOne(RegistrationFormFile $f, string $to, bool $encrypt, bool $dry): string
    {
        // 1. original
        $plain = $this->docs->get($f->disk, $f->path);
        $plain = $f->encrypted ? Crypt::decryptString($plain) : $plain;
        if ($plain === '' || hash('sha256', $plain) !== $f->sha256) {
            throw new RuntimeException('original is missing or does not match its recorded SHA-256');
        }
        if ($dry) { return 'dry'; }

        // 2. deterministic target; reuse a verified occupant, safely clear an unreferenced corrupt one, never touch a referenced one.
        $path = $this->targetPath($f, $to, $encrypt);
        $created = false;
        if (! $this->occupantIsValidCopy($to, $path, $encrypt, (string) $f->sha256)) {
            // 3. write + verify
            if (! $this->docs->put($to, $path, $encrypt ? Crypt::encryptString($plain) : $plain)) {
                throw new RuntimeException('write to target failed');
            }
            $created = true;
            if ($this->store->readBack($to, $path, $encrypt) !== $f->sha256) {
                $this->removeUnreferencedCopy($to, $path);
                throw new RuntimeException('copy did not verify (SHA-256 mismatch on read-back)');
            }
        }

        // 4. repoint inside a transaction. Any exception here = NOTHING committed.
        $fromDisk = $f->disk; $fromPath = $f->path;
        try {
            DB::transaction(function () use ($f, $to, $path, $encrypt, $fromDisk, $fromPath) {
                $row = RegistrationFormFile::whereKey($f->id)->lockForUpdate()->first();
                if (! $row || $row->disk !== $fromDisk || $row->path !== $fromPath) {
                    throw new RuntimeException('the record changed while it was being migrated');
                }
                if ($row->update(['disk' => $to, 'path' => $path, 'encrypted' => $encrypt]) !== true) {
                    throw new RuntimeException('the database update was refused (an Eloquent event cancelled it)');
                }
                $row->refresh();
                if ($row->disk !== $to || $row->path !== $path || (bool) $row->encrypted !== $encrypt) {
                    throw new RuntimeException('after the update the record does not reference the verified copy');
                }
                $this->track($f->id, $fromDisk, $fromPath, (string) $f->sha256, 'copied', null, $to, $path, true);
            });
        } catch (\Throwable $e) {
            if ($created) { $this->removeUnreferencedCopy($to, $path); }   // only if no record references it
            throw $e;
        }

        // 5. post-commit verification. The repoint IS committed: a failure here is 'verify_failed', never an ordinary failed copy.
        $why = $this->postCommitProblem($f->id, $to, $path, $encrypt, (string) $f->sha256);
        if ($why !== null) {
            $this->track($f->id, $fromDisk, $fromPath, (string) $f->sha256, 'verify_failed', $why, $to, $path);
            return 'verify_failed';
        }
        return 'copied';
    }

    /** null when the committed record references the copy and the copy reads back with the recorded SHA-256; otherwise why not. */
    private function postCommitProblem(int $fileId, string $to, string $path, bool $encrypt, string $sha): ?string
    {
        try {
            $row = RegistrationFormFile::query()->whereKey($fileId)->first(['id', 'disk', 'path', 'encrypted']);
            if (! $row || $row->disk !== $to || $row->path !== $path) { return 'the committed record does not reference the copy'; }
            if ($this->store->readBack($to, $path, $encrypt) !== $sha) { return 'the copy does not read back with the recorded SHA-256 after commit'; }
            return null;
        } catch (\Throwable $e) {
            return 'post-commit verification could not run: ' . $this->safe($e);
        }
    }

    /**
     * True if an object already at the target is a correct copy (reuse it). False if the target is free — after safely removing an UNREFERENCED
     * corrupt occupant. Throws (original preserved) if a corrupt occupant is referenced by a record, or its removal cannot be confirmed.
     */
    private function occupantIsValidCopy(string $to, string $path, bool $encrypt, string $sha): bool
    {
        if (! $this->docs->exists($to, $path)) { return false; }
        if ($this->store->readBack($to, $path, $encrypt) === $sha) { return true; }
        if (RegistrationFormFile::where('disk', $to)->where('path', $path)->exists()) {
            throw new RuntimeException('the target name holds an object with the wrong SHA-256 that a record references — it was NOT touched');
        }
        try {
            $this->docs->delete($to, $path);
            $gone = ! $this->docs->exists($to, $path);
        } catch (\Throwable $e) {
            throw new RuntimeException('a corrupt unreferenced object occupies the target and could not be removed (' . class_basename($e) . ')');
        }
        if (! $gone) {
            throw new RuntimeException('a corrupt unreferenced object occupies the target and its removal could not be confirmed');
        }
        $this->warn("        removed a corrupt, unreferenced object at the target name before retrying");
        return false;
    }

    /** "{submission}/{uuid}.{ext}", the uuid derived from file id + SHA-256 + target: retries land on the same name. */
    private function targetPath(RegistrationFormFile $f, string $to, bool $encrypt): string
    {
        $h = hash('sha256', 'ssi-registration-document-migration|' . $f->id . '|' . $f->sha256 . '|' . $to);
        $uuid = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
        $ext = $encrypt ? 'txt' : (strtolower(pathinfo((string) $f->original_name, PATHINFO_EXTENSION)) ?: 'dat');   // never .bin: Cloudinary accounts may block it
        $path = $f->submission_id . '/' . $uuid . '.' . $ext;
        if (! preg_match('#^\d+/[0-9a-f\-]{36}\.[a-z0-9]{2,5}$#', $path)) {
            throw new RuntimeException('cannot build a safe target path');
        }
        return $path;
    }

    /** Remove a copy this run created — but never one that a record references. */
    private function removeUnreferencedCopy(string $disk, string $path): void
    {
        if (RegistrationFormFile::where('disk', $disk)->where('path', $path)->exists()) { return; }
        try { $this->docs->delete($disk, $path); } catch (\Throwable) {
            $this->warn("        could not remove the unused copy {$disk}:{$path} — it will be checked and cleared on the next run");
        }
    }

    // ═══ RECONCILE (actual state wins over the tracking status) ═══════════════════════════════════════════════════════════════════

    /** @return bool true when every unsettled row ended in a safe, known state ('copied' or a re-runnable 'failed') */
    private function reconcileAll(bool $dry, bool $quiet = false): bool
    {
        $ok = true; $seen = 0;
        foreach (RegistrationDocumentMigration::whereIn('status', ['failed', 'verify_failed', 'needs_review'])->orderBy('id')->cursor() as $m) {
            $seen++;
            $old = $m->status;
            [$state, $detail] = $this->inspect($m);
            $new = match ($state) {
                'migrated'      => 'copied',
                'not_migrated'  => 'failed',
                'copy_bad'      => $dry ? 'verify_failed' : $this->revertToOriginal($m, $detail),
                default         => 'needs_review',
            };
            if ($new === 'needs_review') { $ok = false; }
            if (! $dry && ($new !== $m->status || $detail !== $m->detail)) {
                $m->update(['status' => $new, 'detail' => mb_substr((string) $detail, 0, 255)]);
            }
            if (! $quiet || $new !== $old) {
                $this->line(($dry ? 'would mark ' : 'reconciled ') . "#{$m->file_id}: {$state} -> {$new}" . ($detail ? " ({$detail})" : ''));
            }
        }
        if (! $quiet) { $this->line("Reconciled {$seen} unsettled tracking row(s)" . ($dry ? ' (dry run: nothing changed).' : '.')); }
        return $ok;
    }

    /**
     * The ACTUAL state of one tracked document, from the database row and storage (never from the tracking status).
     * @return array{0:'migrated'|'not_migrated'|'copy_bad'|'unknown',1:?string}
     */
    private function inspect(RegistrationDocumentMigration $m): array
    {
        $f = RegistrationFormFile::find($m->file_id);
        if (! $f) { return ['unknown', 'the document record no longer exists']; }
        if ($f->disk === $m->from_disk && $f->path === $m->from_path) { return ['not_migrated', 'the record still points at the original']; }
        if ($m->to_disk === null || $f->disk !== $m->to_disk || $f->path !== $m->to_path) { return ['unknown', 'the record points at neither the original nor the recorded copy']; }
        try { $copyOk = $this->store->readBack($f->disk, $f->path, (bool) $f->encrypted) === $m->sha256; } catch (\Throwable) { $copyOk = false; }
        return $copyOk ? ['migrated', null] : ['copy_bad', 'the record points at the copy but the copy does not read back with the recorded SHA-256'];
    }

    /** Record -> copy, copy bad: repoint the record back to the ORIGINAL if (and only if) the original still verifies. */
    private function revertToOriginal(RegistrationDocumentMigration $m, ?string $detail): string
    {
        try {
            $plain = $this->docs->get($m->from_disk, $m->from_path);
            // The original was written with the encryption setting it had then; try that first, then the other form.
            $wasEncrypted = $this->decryptsTo($plain, $m->sha256);
            if ($wasEncrypted === null) { return 'needs_review'; }
            DB::transaction(function () use ($m, $wasEncrypted) {
                $row = RegistrationFormFile::whereKey($m->file_id)->lockForUpdate()->first();
                if (! $row || $row->disk !== $m->to_disk || $row->path !== $m->to_path) { throw new RuntimeException('record changed'); }
                if ($row->update(['disk' => $m->from_disk, 'path' => $m->from_path, 'encrypted' => $wasEncrypted]) !== true) { throw new RuntimeException('update refused'); }
                $row->refresh();
                if ($row->disk !== $m->from_disk || $row->path !== $m->from_path) { throw new RuntimeException('revert did not persist'); }
            });
            $this->warn("        #{$m->file_id}: copy was bad; record repointed back to the verified original (a normal re-run will copy it again)");
            return 'failed';
        } catch (\Throwable) {
            return 'needs_review';
        }
    }

    /** true = encrypted bytes that decrypt to $sha; false = plain bytes with $sha; null = neither. */
    private function decryptsTo(string $raw, string $sha): ?bool
    {
        try { if (hash('sha256', Crypt::decryptString($raw)) === $sha) { return true; } } catch (\Throwable) {}
        return hash('sha256', $raw) === $sha ? false : null;
    }

    // ═══ PURGE (separate, explicit; actual-state checks every time) ═════════════════════════════════════════════════════════════════

    private function purgeAll(bool $dry, int $limit): int
    {
        $ok = $bad = 0;
        $blocked = RegistrationDocumentMigration::whereIn('status', ['failed', 'verify_failed', 'needs_review'])->count();
        foreach (RegistrationDocumentMigration::whereIn('status', self::PURGEABLE)->orderBy('id')->cursor() as $m) {
            if ($limit > 0 && ($ok + $bad) >= $limit) { break; }
            $this->purgeOne($m, $dry) ? $ok++ : $bad++;
        }
        $this->newLine();
        if ($blocked > 0) {
            $this->warn("{$blocked} record(s) are failed / verify_failed / needs_review: their originals are NOT purge-eligible. Run --reconcile and re-run the copy first.");
        }
        $this->line($dry ? "Dry run: {$ok} original(s) would be deleted, {$bad} refused. Nothing was changed." : "Originals deleted and confirmed: {$ok}; not deleted / not confirmed: {$bad}.");
        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function purgeOne(RegistrationDocumentMigration $m, bool $dry): bool
    {
        try {
            [$state, $detail] = $this->inspect($m);
            if ($state !== 'migrated') {
                throw new RuntimeException('not safely migrated: ' . ($detail ?? $state));
            }
            if ($m->from_disk === $m->to_disk && $m->from_path === $m->to_path) {
                throw new RuntimeException('original and copy are the same object');
            }
            if (RegistrationFormFile::where('disk', $m->from_disk)->where('path', $m->from_path)->exists()) {
                throw new RuntimeException('a record still references the original');
            }
            if ($dry) { $this->line("would delete original of #{$m->file_id} on {$m->from_disk} (copy and record verified)"); return true; }

            $this->docs->delete($m->from_disk, $m->from_path);
            if ($this->docs->exists($m->from_disk, $m->from_path)) {
                throw new RuntimeException('the original is still present after delete');
            }
            $public = $this->publicUrlStatus($m->from_disk, $m->from_path);
            if ($public !== null && $public < 400) {
                throw new RuntimeException("deleted at origin but its old public URL still answers HTTP {$public} (CDN cache?) — re-run --purge-originals later");
            }
            $m->update(['status' => 'original_deleted', 'original_deleted_at' => now(), 'detail' => $public === null ? 'deleted; no public URL form' : "deleted; old public URL HTTP {$public}"]);
            $this->info("        original of #{$m->file_id} deleted and confirmed inaccessible");
            return true;
        } catch (\Throwable $e) {
            $why = $this->safe($e);
            if (! $dry) { $m->update(['status' => 'purge_failed', 'detail' => mb_substr($why, 0, 255)]); }
            $this->error("        original of #{$m->file_id} NOT deleted: {$why}");
            return false;
        }
    }

    /** Unauthenticated status of the old object's public URL; null when the disk has no http(s) URL form (e.g. local / private). */
    private function publicUrlStatus(string $disk, string $path): ?int
    {
        if (RegistrationDocumentDisk::isPrivate($disk) || StorageHealth::driverOf($disk) === null) { return null; }
        try { $url = Storage::disk($disk)->url($path); } catch (\Throwable) { return null; }
        if (! is_string($url) || ! preg_match('#^https?://#i', $url)) { return null; }
        try { return Http::timeout(15)->withoutRedirecting()->get($url)->status(); }
        catch (\Throwable) { throw new RuntimeException('could not check the old public URL'); }
    }

    // ═══ REPORT ════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    private function report(): int
    {
        $rows = RegistrationDocumentMigration::orderBy('id')->get();
        $pending = RegistrationFormFile::where('disk', '!=', (string) config('forms.files.disk'))->count();
        $c = $rows->groupBy('status')->map->count();
        $this->table(['Status', 'Meaning', 'Records'], [
            ['copied', 'copied + verified; record repointed; ORIGINAL PRESERVED (purge-eligible)', $c['copied'] ?? 0],
            ['original_deleted', 'original deleted and confirmed inaccessible', $c['original_deleted'] ?? 0],
            ['purge_failed', 'copy fine; original NOT confirmed deleted (see detail; retry purge)', $c['purge_failed'] ?? 0],
            ['verify_failed', 'repoint committed but not verified; original preserved; purge BLOCKED until --reconcile', $c['verify_failed'] ?? 0],
            ['needs_review', 'actual state unsafe/unknown; nothing changed; purge BLOCKED', $c['needs_review'] ?? 0],
            ['failed', 'not repointed; record and original unchanged; re-run the copy', $c['failed'] ?? 0],
            ['(not yet migrated)', 'records on another storage target than FORM_APPLICATION_DISK', $pending],
        ]);
        $this->table(['File', 'From', 'To', 'Status', 'Attempts', 'Detail', 'Updated'],
            $rows->map(fn ($r) => [$r->file_id, $r->from_disk, $r->to_disk ?? '—', $r->status, $r->attempts, $r->detail ?? '', optional($r->updated_at)->toDateTimeString()])->all());

        $file = storage_path('app/registration-document-migration-report-' . now()->format('Ymd-His') . '.csv');
        $h = fopen($file, 'w');
        fputcsv($h, ['file_id', 'from_disk', 'from_path', 'to_disk', 'to_path', 'status', 'attempts', 'detail', 'copied_at', 'original_deleted_at', 'updated_at']);
        foreach ($rows as $r) {
            fputcsv($h, [$r->file_id, $r->from_disk, $r->from_path, $r->to_disk, $r->to_path, $r->status, $r->attempts, $r->detail,
                optional($r->copied_at)->toDateTimeString(), optional($r->original_deleted_at)->toDateTimeString(), optional($r->updated_at)->toDateTimeString()]);
        }
        fclose($h);
        $this->info("CSV written to {$file}");
        return self::SUCCESS;
    }

    // ═══ helpers ═══════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** Upsert the ONE tracking row for (file, original location). $mustSucceed = inside the repoint transaction (no record = no repoint). */
    private function track(int $fileId, string $fromDisk, string $fromPath, string $sha, string $status, ?string $detail, ?string $toDisk = null, ?string $toPath = null, bool $mustSucceed = false): void
    {
        try {
            $m = RegistrationDocumentMigration::firstOrNew(['file_id' => $fileId, 'from_disk' => $fromDisk, 'from_path' => $fromPath]);
            if ($status !== 'verify_failed') { $m->attempts = $m->exists ? $m->attempts + 1 : 1; }   // verify_failed is the same attempt
            $m->fill(['sha256' => $sha, 'status' => $status, 'detail' => $detail !== null ? mb_substr($detail, 0, 255) : null]
                + ($toDisk !== null ? ['to_disk' => $toDisk, 'to_path' => $toPath] : [])
                + ($status === 'copied' ? ['copied_at' => now()] : []));
            $m->save();
        } catch (\Throwable $e) {
            if ($mustSucceed) { throw $e; }
            $this->warn('        (could not record this outcome in registration_document_migrations: ' . class_basename($e) . ')');
        }
    }

    private function safe(\Throwable $e): string
    {
        return $e instanceof RuntimeException ? StorageHealth::redact($e->getMessage()) : class_basename($e) . ': ' . StorageHealth::redact($e->getMessage());
    }
}
