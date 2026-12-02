<?php
// LOCATION: app/Services/Applicant/Storage/ApplicantDocumentSelfTest.php
//
// Security + storage verification for applicant documents. EVERY check must pass for passed() to be true; a skipped check is a failure; "could not determine"
// is a failure. A publicly reachable asset is a security FAILURE. Nothing returned from here contains credentials, signatures, URLs or document bytes.

namespace App\Services\Applicant\Storage;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ApplicantDocumentSelfTest
{
    /** @var array<int,array{name:string,passed:bool,detail:string}> */
    private array $checks = [];

    public function __construct(private CloudinaryRawClient $client) {}

    public function passed(): bool
    {
        return $this->checks !== [] && collect($this->checks)->every(fn ($c) => $c['passed']);
    }

    /** @return array<int,array{name:string,passed:bool,detail:string}> */
    public function checks(): array { return $this->checks; }

    private function record(string $name, bool $passed, string $detail = ''): bool
    {
        $this->checks[] = ['name' => $name, 'passed' => $passed, 'detail' => $detail];
        return $passed;
    }

    /** Record a failure for every check that can no longer run, so a half-run self-test can never look successful. */
    private function skipRest(array $names, string $why): void { foreach ($names as $n) $this->record($n, false, "not run: $why"); }

    public function run(): static
    {
        $this->checks = [];
        $cleanupId = null; $payloadFile = null;
        $all = ['upload', 'asset exists after upload', 'authorised read-back returns identical bytes (SHA-256)', 'unsigned public access is refused on every delivery form', 'delete removes the asset', 'asset is unreachable after delete'];
        try {
            // 1. configuration — the self-test verifies the PRODUCTION driver
            if (!$this->record('driver is cloudinary', config('applicant_documents.driver') === 'cloudinary', 'applicant documents must use the cloudinary driver; the private local driver is for development/staging only')) { $this->skipRest($all, 'driver is not cloudinary'); return $this; }
            if (!$this->record('cloudinary credentials configured', CloudinaryConfig::isConfigured(), 'CLOUDINARY_URL (or KEY/SECRET/CLOUD_NAME) must be set')) { $this->skipRest($all, 'credentials missing'); return $this; }
            $problems = $this->client->capabilityProblems();
            if (!$this->record('installed Cloudinary SDK provides the required methods', $problems === [], $problems ? 'missing: ' . implode(', ', $problems) : '')) { $this->skipRest($all, 'SDK capability missing'); return $this; }

            // 2. upload a file of the LARGEST accepted size (also confirms Cloudinary accepts that size)
            $kb = (int) (config('applicant_documents.selftest_max_kb') ?: config('applicant_documents.max_kb', 5120));
            $bytes = random_bytes($kb * 1024); $hash = hash('sha256', $bytes);
            $payloadFile = tempnam(sys_get_temp_dir(), 'ssi-st'); file_put_contents($payloadFile, $bytes);
            $id = trim((string) config('applicant_documents.cloudinary_folder'), '/') . '/selftest/' . Str::uuid() . '.bin';
            $cleanupId = $id;
            try { $this->client->upload($payloadFile, $id); $up = true; $upDetail = "$kb KB accepted"; } catch (\Throwable $e) { $up = false; $upDetail = 'upload failed: ' . class_basename($e); }
            if (!$this->record('upload', $up, $upDetail)) { $this->skipRest(array_slice($all, 1), 'upload failed'); return $this; }

            // 3. existence + authorised read-back + integrity
            try { $exists = $this->client->exists($id); } catch (\Throwable $e) { $exists = false; }
            $this->record('asset exists after upload', $exists);
            try { $ok = hash_equals($hash, hash('sha256', $this->client->download($id))); $d = $ok ? 'hash matches' : 'hash mismatch'; } catch (\Throwable $e) { $ok = false; $d = 'authorised retrieval failed: ' . class_basename($e); }
            $this->record('authorised read-back returns identical bytes (SHA-256)', $ok, $d);

            // 4. unsigned public access must be refused on every delivery form; undeterminable = failure
            try {
                $st = $this->client->unsignedAccessStatuses($id);
                $open = array_keys(array_filter($st, fn ($c) => $c < 400));
                $this->record('unsigned public access is refused on every delivery form', $st !== [] && $open === [], $open ? 'PUBLICLY ACCESSIBLE via: ' . implode(', ', $open) . ' — SECURITY FAILURE' : 'all refused (' . implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($st), $st)) . ')');
            } catch (\Throwable $e) { $this->record('unsigned public access is refused on every delivery form', false, 'could not determine: ' . class_basename($e)); }

            // 5. deletion, verified
            try { $this->client->delete($id); $gone = !$this->client->exists($id); $dd = $gone ? 'removed' : 'asset still present after delete'; } catch (\Throwable $e) { $gone = false; $dd = 'delete failed: ' . class_basename($e); }
            $this->record('delete removes the asset', $gone, $dd);
            if ($gone) $cleanupId = null;
            try { $this->client->download($id); $unreachable = false; } catch (\Throwable) { $unreachable = $gone; }
            $this->record('asset is unreachable after delete', $unreachable);
        } catch (\Throwable $e) {
            $this->record('self-test ran to completion', false, 'unexpected error: ' . class_basename($e));
        } finally {
            if ($payloadFile) @unlink($payloadFile);
            if ($cleanupId !== null) {   // delete did not run or did not succeed: try once more and say so loudly if it cannot be confirmed
                try { $this->client->delete($cleanupId); if ($this->client->exists($cleanupId)) throw new \RuntimeException('present'); }
                catch (\Throwable $e) { Log::critical('applicant_documents_selftest_cleanup_unconfirmed', ['public_id' => $cleanupId]); $this->record('cleanup of the throw-away asset', false, 'could not be confirmed; id written to the log for manual removal'); }
            }
        }
        return $this;
    }
}
