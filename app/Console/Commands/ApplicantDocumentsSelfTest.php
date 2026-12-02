<?php
// LOCATION: app/Console/Commands/ApplicantDocumentsSelfTest.php
//
//   php artisan applicant:documents:selftest
//
// Run against a STAGING Cloudinary account before enabling applicant documents. Exit code 0 ONLY if every check passes; any failed, skipped or undeterminable
// check (including a publicly reachable asset) exits 1. Output contains check names and generic details only: no credentials, signatures, URLs or content.

namespace App\Console\Commands;

use App\Services\Applicant\Storage\ApplicantDocumentSelfTest;
use Illuminate\Console\Command;

class ApplicantDocumentsSelfTest extends Command
{
    protected $signature = 'applicant:documents:selftest';
    protected $description = 'Verify private Cloudinary storage for applicant documents (upload, read-back, integrity, unsigned access refused, delete). Fails closed.';

    public function handle(ApplicantDocumentSelfTest $test): int
    {
        $test->run();
        foreach ($test->checks() as $c) {
            $line = ($c['passed'] ? 'PASS  ' : 'FAIL  ') . $c['name'] . ($c['detail'] !== '' ? " — {$c['detail']}" : '');
            $c['passed'] ? $this->info($line) : $this->error($line);
        }
        if ($test->passed()) { $this->info('SELF-TEST PASSED: every required storage and security check passed.'); return self::SUCCESS; }
        $this->error('SELF-TEST FAILED: do NOT enable applicant document uploads until every check passes.');
        return self::FAILURE;
    }
}
