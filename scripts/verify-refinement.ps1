# scripts/verify-refinement.ps1 — runs EVERY check for the Dec 2026 registration refinement on the developer machine and saves the output.
#
# Run from the backend folder in PowerShell:
#     powershell -ExecutionPolicy Bypass -File scripts\verify-refinement.ps1
# Optional (local MySQL, e.g. XAMPP; NEVER Railway):
#     powershell -ExecutionPolicy Bypass -File scripts\verify-refinement.ps1 -MysqlUser root -MysqlPassword "" -ScratchDb ssi_refine_test
#     add -SkipMysql to run only the SQLite test suite.
#
# Safety: the MySQL steps refuse to run unless the host is 127.0.0.1/localhost AND the database name contains "test". They use their own
# scratch database (created if missing, rebuilt from scratch) and override DB_* for THIS PowerShell window only; your .env is not read for the
# database and is never changed. Nothing touches Railway, Cloudinary or the live database. Results go to verify-results\ (zip and send it).
param(
    [string]$MysqlHost = "127.0.0.1",
    [string]$MysqlPort = "3306",
    [string]$MysqlUser = "root",
    [string]$MysqlPassword = "",
    [string]$ScratchDb = "ssi_refine_test",
    [switch]$SkipMysql
)
$ErrorActionPreference = "Continue"
$out = Join-Path (Get-Location) "verify-results"
New-Item -ItemType Directory -Force -Path $out | Out-Null
$summary = @()
function Step($name, $file, [scriptblock]$cmd) {
    Write-Host "`n=== $name ===" -ForegroundColor Cyan
    $path = Join-Path $out $file
    & $cmd 2>&1 | Tee-Object -FilePath $path
    $code = $LASTEXITCODE
    $script:summary += ("{0,-58} exit {1}  ({2})" -f $name, $code, $file)
}

"Started: $(Get-Date -Format o)" | Set-Content (Join-Path $out "00-environment.txt")
php -v 2>&1 | Add-Content (Join-Path $out "00-environment.txt")
php artisan --version 2>&1 | Add-Content (Join-Path $out "00-environment.txt")
php -m 2>&1 | Select-String -Pattern "pdo_sqlite|pdo_mysql|sodium|intl|gd|zip" | Add-Content (Join-Path $out "00-environment.txt")

# Pest runs with memory_limit=2G: the full suite (2,000+ tests) does not fit in PHP's default 128 MB.
# Tests must never see a cached config that points at a real database.
php artisan config:clear | Out-Null

# 1. The COMPLETE backend suite (SQLite in-memory, phpunit.xml) — every existing test plus the new / updated ones.
Step "1. Backend: full test suite (SQLite, Pest)" "01-backend-full-suite.txt" { php -d memory_limit=2G vendor/bin/pest --log-junit (Join-Path $out "01-backend-junit.xml") }

# 2. The new and updated tests on their own, for a short readable list.
$targeted = "RegistrationStaffMessagingTest|FormConfigurationTest|DailyTaskAutomationTest|PublicRegistrationGoLiveTest|FormManagementTest|FormDefaultsArchiveStorageTest|FormPublicAccessTest|InvestorFormAudienceTest|ProgrammeDailyTasksAndNeedsTest|ProgrammeTasksAndContentTest|FormNotificationsTest|RegistrationApprovalBridgeTest"
Step "2. Backend: refinement tests (verbose)" "02-backend-refinement-tests.txt" { php -d memory_limit=2G vendor/bin/pest --filter="$targeted" }

# 3. Existing areas that must not break (also inside step 1; listed separately so they are easy to read).
$regression = "RegistrationEmailTest|RegistrationStageResponseTest|PrivacyPolicyRegistrationTest|RegistrationResumeSecurityTest|RegistrationReviewTest|RegistrationHardeningTest|InvestorWalletTest|InvestorIdorTest|DepositAccountingTest|InvestmentSettlementTest|FinancialTeamTest|StaffChannelRichTextTest|FinancialRichMessageTest|DashboardMessagingTest|MarvflowMessagesTest|MarvflowDirectMessagesTest|MarvflowRepliesTest|TeamDocumentAttachmentTest|ProgrammeDashboardAccessTest|ProgrammeInvestmentPathTest|ApplicantPortalTest|ApplicantDocumentsTest|RegistrationRoleSecurityTest|RegistrationTeamBoundaryTest"
Step "3. Backend: investor / OTP / KYC / deposits / messaging / programmes / Applicant Portal" "03-backend-regression-areas.txt" { php -d memory_limit=2G vendor/bin/pest --filter="$regression" }

if (-not $SkipMysql) {
    if (($MysqlHost -ne "127.0.0.1" -and $MysqlHost -ne "localhost") -or ($ScratchDb -notmatch "test")) {
        "REFUSED: MySQL host must be local and the database name must contain 'test'." | Tee-Object (Join-Path $out "04-mysql-REFUSED.txt")
    } else {
        $env:DB_CONNECTION = "mysql"; $env:DB_HOST = $MysqlHost; $env:DB_PORT = $MysqlPort; $env:DB_DATABASE = $ScratchDb
        $env:DB_USERNAME = $MysqlUser; $env:DB_PASSWORD = $MysqlPassword
        php -r "`$p=new PDO('mysql:host=$MysqlHost;port=$MysqlPort', getenv('DB_USERNAME'), getenv('DB_PASSWORD')); `$p->exec('CREATE DATABASE IF NOT EXISTS ``$ScratchDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); echo 'scratch database ready: $ScratchDb', PHP_EOL;" 2>&1 | Tee-Object (Join-Path $out "04-mysql-create-db.txt")

        # 4. Every migration from zero on MySQL, then the two new ones rolled back and re-applied (with a legacy Admin<->Financial row in between).
        Step "4a. MySQL: migrate:fresh (all migrations)" "04a-mysql-migrate-fresh.txt" { php artisan migrate:fresh --force }
        Step "4b. MySQL: schema check after migrate" "04b-mysql-schema-present.txt" { php scripts/verify-schema.php present }
        Step "4c. MySQL: rollback the two refinement migrations" "04c-mysql-rollback.txt" { php artisan migrate:rollback --step=2 --force }
        Step "4d. MySQL: schema check after rollback" "04d-mysql-schema-absent.txt" { php scripts/verify-schema.php absent }
        Step "4e. MySQL: legacy Financial-channel row" "04e-mysql-legacy-row.txt" { php scripts/verify-schema.php legacy-row }
        Step "4f. MySQL: re-apply migrations" "04f-mysql-migrate-again.txt" { php artisan migrate --force }
        Step "4g. MySQL: schema + legacy row after re-apply" "04g-mysql-schema-present-again.txt" { php scripts/verify-schema.php present }
        Step "4h. MySQL: migrate:status" "04h-mysql-migrate-status.txt" { php artisan migrate:status }

        # 5. The existing MySQL-only concurrency suite (row locks / uniqueness), on the same scratch database.
        Step "5. MySQL: concurrency test suite (phpunit.mysql.xml)" "05-mysql-suite.txt" { php -d memory_limit=2G vendor/bin/phpunit -c phpunit.mysql.xml }

        Remove-Item Env:DB_CONNECTION, Env:DB_HOST, Env:DB_PORT, Env:DB_DATABASE, Env:DB_USERNAME, Env:DB_PASSWORD -ErrorAction SilentlyContinue
    }
} else {
    "SKIPPED by -SkipMysql" | Set-Content (Join-Path $out "04-mysql-SKIPPED.txt")
}

"Finished: $(Get-Date -Format o)`n" + ($summary -join "`n") | Tee-Object (Join-Path $out "99-summary.txt")
Compress-Archive -Path (Join-Path $out "*") -DestinationPath "verify-results.zip" -Force
Write-Host "`nDone. Send verify-results.zip (in this folder)." -ForegroundColor Green
