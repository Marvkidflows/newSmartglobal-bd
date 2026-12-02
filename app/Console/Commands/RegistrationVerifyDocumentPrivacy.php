<?php
// LOCATION: app/Console/Commands/RegistrationVerifyDocumentPrivacy.php
//
//   php artisan registration:verify-document-privacy
//
// STAGING verification of Registration applicant-document privacy against the REAL Cloudinary account configured in .env (never a mock).
// It exercises the real code paths end to end:
//   * the document is uploaded through FormFileStore::store() (encryption + private upload + read-back + SHA-256);
//   * retrieval is requested through the REAL HTTP routes (in-process kernel) with real Sanctum tokens for an officer, a Management user,
//     an unrelated investor, and with no / an invalid token;
//   * Cloudinary itself is asked for the asset unsigned on every delivery form, and with valid / expired / tampered signed links.
// Isolation: every database row it creates (users, tokens, form, application, file rows, history) is inside ONE transaction that is ROLLED BACK.
// Every Cloudinary object it creates is deleted at the end and its absence confirmed; anything that cannot be confirmed is reported (public id only).
// Nothing secret is printed or logged: no URL, signature, token or document content — only check names, HTTP status codes and outcomes.

namespace App\Console\Commands;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use App\Models\User;
use App\Services\Forms\CloudinarySignedDeliveryProbe;
use App\Services\Forms\FormFileStore;
use App\Services\Forms\RegistrationDocumentDisk;
use App\Services\Forms\StorageUnavailableException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RegistrationVerifyDocumentPrivacy extends Command
{
    protected $signature = 'registration:verify-document-privacy';
    protected $description = 'STAGING: prove against real Cloudinary that Registration documents are private and only authorised users can retrieve them.';

    private array $checks = [];
    /** @var list<array{0:string,1:string}> [disk, path] of every object this run created */
    private array $created = [];

    public function handle(FormFileStore $store, CloudinarySignedDeliveryProbe $probe): int
    {
        $disk = $store->diskName();
        $docs = $store->documents();

        // ── preconditions ────────────────────────────────────────────────────────────────────────────────────────────────
        $pre = [
            ['document disk is ' . RegistrationDocumentDisk::PRIVATE, RegistrationDocumentDisk::isPrivate($disk), "FORM_APPLICATION_DISK is '$disk'"],
            ['Cloudinary credentials configured', \App\Services\Applicant\Storage\CloudinaryConfig::isConfigured(), 'CLOUDINARY_URL'],
            ['installed SDK provides private-delivery methods', ($p = $docs->client()->capabilityProblems()) === [], $p ? 'missing: ' . implode(', ', $p) : 'ok'],
            ['signed-link probe uses the real SDK transport and production TTL (' . $probe->ttl() . ' s)', $probe->available(), 'the bound CloudinaryRawClient is not the real SDK client'],
            ['documents are encrypted (APP_KEY)', (bool) config('forms.files.encrypt') && (bool) config('app.key'), 'FORM_APPLICATION_ENCRYPT'],
        ];
        foreach ($pre as [$n, $ok, $d]) { $this->record($n, $ok, $ok ? '' : $d); }
        if (collect($pre)->contains(fn ($c) => ! $c[1])) {
            return $this->finish('Preconditions failed: nothing was uploaded.');
        }

        $originalCloudUrl = config('cloudinary.cloud_url');
        DB::beginTransaction();
        try {
            // ── throw-away actors + application (rolled back) ───────────────────────────────────────────────────────────
            $officer  = $this->user('registration_member');
            $manager  = $this->user('admin');
            $investor = $this->user('investor');
            $tok = fn (User $u) => $u->createToken('privacy-verify', ['*'], now()->addMinutes(15))->plainTextToken;
            [$tOfficer, $tManager, $tInvestor] = [$tok($officer), $tok($manager), $tok($investor)];

            $form = RegistrationForm::create([
                'slug' => 'privacy-verify-' . Str::lower(Str::random(10)), 'title' => 'Privacy verification (temporary)', 'description' => 'temporary',
                'category' => 'recruitment', 'programme_name' => null, 'purpose' => 'verification', 'target_audience' => 'none', 'eligibility_notes' => 'none',
                'responsible_department' => 'Registration Team', 'review_criteria' => 'none', 'status' => 'draft', 'version' => 1, 'enabled' => false,
                'visibility_public' => false, 'visibility_investor' => false, 'created_by' => $officer->id, 'updated_by' => $officer->id,
            ]);
            $s = RegistrationFormSubmission::create([
                'reference' => RegistrationFormSubmission::generateReference(), 'form_id' => $form->id, 'form_version' => 1, 'form_title' => $form->title,
                'category' => 'recruitment', 'applicant_name' => 'Privacy Check', 'applicant_email' => 'privacy-check@invalid.example',
                'answers' => [], 'fields_snapshot' => [], 'channel' => 'public', 'status' => 'submitted',
                'access_token_hash' => RegistrationFormSubmission::hashToken(Str::random(32)), 'submitted_at' => now(),
            ]);

            // ── upload through the real path ────────────────────────────────────────────────────────────────────────────
            [$f1, $plain1] = $this->upload($store, $s, 'cv');
            $this->record('upload: stored privately, read back and SHA-256 verified before the record was created', $f1 !== null, $f1 ? '' : 'upload failed');
            if (! $f1) { throw new \RuntimeException('UploadFailedRemainingChecksNotRun'); }
            $url = "/api/registration/form-applications/{$s->id}/files/{$f1->id}";

            // 1-4 application authorisation (real routes, real tokens)
            $r = $this->get($url, $tOfficer);
            $this->record('1. Registration Team officer can retrieve the document', $r->getStatusCode() === 200 && hash('sha256', $r->getContent()) === $f1->sha256, 'HTTP ' . $r->getStatusCode());
            $r = $this->get($url, $tManager);
            $this->record('2. Management user can retrieve the document', $r->getStatusCode() === 200 && hash('sha256', $r->getContent()) === $f1->sha256, 'HTTP ' . $r->getStatusCode());
            $r = $this->get($url, $tInvestor);
            $this->record('3. unrelated investor cannot retrieve it', $r->getStatusCode() >= 400 && ! str_contains($r->getContent(), substr($plain1, 0, 24)), 'HTTP ' . $r->getStatusCode());
            $r = $this->get($url, null);
            $this->record('4. unauthenticated visitor cannot retrieve it', $r->getStatusCode() === 401, 'HTTP ' . $r->getStatusCode());

            // 5-7 Cloudinary delivery
            $pid = RegistrationDocumentDisk::publicId($f1->path);
            try {
                $st = $docs->client()->unsignedAccessStatuses($pid);
                $open = array_keys(array_filter($st, fn ($c) => $c < 400));
                $this->record('5. unsigned public delivery is rejected on every URL form', $st !== [] && $open === [], $this->statuses($st));
            } catch (\Throwable $e) { $this->record('5. unsigned public delivery is rejected on every URL form', false, 'undeterminable: ' . class_basename($e)); }

            $valid = $this->probe(fn () => $probe->fresh($pid));
            $tampered = $this->probe(fn () => $probe->fresh($pid, true));
            $this->record('6. a copied/altered asset link cannot bypass authorisation (positive control: valid signed link works server-side)',
                $valid === 200 && $tampered !== null && $tampered >= 400, "valid=" . ($valid ?? 'error') . ", tampered=" . ($tampered ?? 'error') . ', unsigned: see 5');
            $this->line('Waiting for a production signed link to expire (' . ($probe->ttl() + 5) . ' s)…');
            $expired = $this->probe(fn () => $probe->afterExpiry($pid)[0]);
            $badToken = $this->get($url, 'invalid|' . Str::random(40))->getStatusCode();
            $officer->tokens()->delete();
            $revoked = $this->get($url, $tOfficer)->getStatusCode();
            $tOfficer = $tok($officer);
            $this->record('7. expired / invalid access is rejected (production link, production TTL ' . $probe->ttl() . ' s)', $valid === 200 && $expired !== null && $expired >= 400 && $badToken === 401 && $revoked === 401,
                "expired production link=" . ($expired ?? 'error') . ", invalid token=$badToken, revoked token=$revoked");

            // 10 replacement keeps the previous valid document (Registration never deletes on a new upload)
            [$f2] = $this->upload($store, $s, 'cv');
            $a = $f2 ? $this->get($url, $tOfficer) : null;
            $b = $f2 ? $this->get("/api/registration/form-applications/{$s->id}/files/{$f2->id}", $tOfficer) : null;
            $this->record('10. a replacement upload preserves the previous valid document',
                $f2 && $a->getStatusCode() === 200 && hash('sha256', $a->getContent()) === $f1->sha256 && $b->getStatusCode() === 200 && hash('sha256', $b->getContent()) === $f2->sha256,
                $f2 ? 'previous HTTP ' . $a->getStatusCode() . ', new HTTP ' . $b->getStatusCode() : 'replacement upload failed');

            // 9 failed upload leaves no record (real Cloudinary refusal: wrong API secret)
            $before = RegistrationFormFile::count();
            $cloud = \App\Services\Applicant\Storage\CloudinaryConfig::cloudName();
            config(['cloudinary.cloud_url' => 'cloudinary://000000000000000:invalid-secret-for-verification@' . $cloud]);
            $refused = false;
            try { $this->upload($store, $s, 'cv', true); } catch (StorageUnavailableException) { $refused = true; }
            config(['cloudinary.cloud_url' => $originalCloudUrl]);
            $this->record('9. a failed upload leaves no database record', $refused && RegistrationFormFile::count() === $before, $refused ? 'upload refused by Cloudinary; rows unchanged' : 'upload was NOT refused');

            // 8 deletion prevents subsequent retrieval
            $docs->delete($disk, $f1->path);
            $gone = ! $docs->exists($disk, $f1->path);
            $after = $this->get($url, $tOfficer)->getStatusCode();
            $signedAfter = $this->probe(fn () => $probe->fresh($pid));
            $this->record('8. deletion prevents subsequent retrieval', $gone && $after === 404 && $signedAfter !== null && $signedAfter >= 400,
                "asset gone=" . ($gone ? 'yes' : 'NO') . ", officer HTTP $after, signed link " . ($signedAfter ?? 'error'));
            if ($gone) { $this->created = array_values(array_filter($this->created, fn ($c) => $c[1] !== $f1->path)); }
        } catch (\Throwable $e) {
            $this->record('verification ran to completion', false, $e->getMessage() === 'UploadFailedRemainingChecksNotRun' ? 'upload failed: remaining checks not run' : 'unexpected error: ' . class_basename($e));
        } finally {
            config(['cloudinary.cloud_url' => $originalCloudUrl]);
            DB::rollBack();
            $this->cleanup($docs);
        }

        return $this->finish();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function user(string $role): User
    {
        $u = new User();
        $u->forceFill([
            'name' => 'Privacy verify ' . $role, 'full_name' => 'Privacy verify ' . $role, 'email' => 'privacy-verify-' . Str::lower(Str::random(12)) . '@invalid.example',
            'password' => Hash::make(Str::random(40)), 'role' => $role, 'status' => 'active', 'email_verified_at' => now(),
            'registration_stage' => 4, 'registration_completed' => true, 'balance' => 0,
        ])->save();
        return $u;
    }

    /** @return array{0:?RegistrationFormFile,1:string} */
    private function upload(FormFileStore $store, RegistrationFormSubmission $s, string $field, bool $rethrow = false): array
    {
        $plain = "%PDF-1.4\n% SSI privacy verification " . bin2hex(random_bytes(16)) . "\n" . random_bytes(4096) . "\n%%EOF";
        $tmp = tempnam(sys_get_temp_dir(), 'ssi-pv');
        file_put_contents($tmp, $plain);
        try {
            $f = $store->store(new UploadedFile($tmp, 'privacy-check.pdf', 'application/pdf', null, true), $s, $field, 'staff', null, true);
            $this->created[] = [$f->disk, $f->path];
            return [$f, $plain];
        } catch (\Throwable $e) {
            if ($rethrow) throw $e;
            $this->error('upload error: ' . class_basename($e));
            return [null, $plain];
        } finally {
            @unlink($tmp);
        }
    }

    private function get(string $uri, ?string $token): \Symfony\Component\HttpFoundation\Response
    {
        app('auth')->forgetGuards();
        $server = ['HTTP_ACCEPT' => 'application/json'] + ($token ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);
        return app(Kernel::class)->handle(Request::create($uri, 'GET', [], [], [], $server));
    }

    private function probe(callable $fn): ?int
    {
        try { return $fn(); } catch (\Throwable) { return null; }
    }

    private function statuses(array $st): string
    {
        return implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($st), $st));
    }

    private function cleanup(RegistrationDocumentDisk $docs): void
    {
        $left = [];
        foreach ($this->created as [$disk, $path]) {
            try { $docs->delete($disk, $path); if ($docs->exists($disk, $path)) $left[] = RegistrationDocumentDisk::publicId($path); }
            catch (\Throwable) { $left[] = RegistrationDocumentDisk::publicId($path); }
        }
        $this->created = [];
        $this->record('cleanup: every object created by this run was deleted', $left === [], $left ? 'remove manually: ' . implode(', ', $left) : '');
    }

    private function record(string $name, bool $ok, string $detail = ''): void
    {
        $this->checks[] = [$name, $ok ? 'PASS' : 'FAIL', $detail];
    }

    private function finish(?string $msg = null): int
    {
        $this->table(['Check', 'Result', 'Detail'], $this->checks);
        $failed = collect($this->checks)->contains(fn ($c) => $c[1] !== 'PASS');
        if ($msg) $this->line($msg);
        $failed ? $this->error('FAILED: Registration document privacy is NOT verified.') : $this->info('All privacy and access-control checks passed against the configured Cloudinary account.');
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
