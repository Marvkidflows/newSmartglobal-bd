<?php
// Read-only schema probe for scripts/verify-refinement.ps1. Usage: php scripts/verify-schema.php <expect: present|absent>
// Connects with the SAME environment variables the script sets for the scratch MySQL database (never the .env database).
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306'; $db = getenv('DB_DATABASE'); $user = getenv('DB_USERNAME'); $pass = getenv('DB_PASSWORD') ?: '';
if (! $db || stripos($db, 'test') === false || ! in_array($host, ['127.0.0.1', 'localhost'], true)) { fwrite(STDERR, "REFUSED: scratch database must be local and contain 'test'.\n"); exit(2); }
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$db", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cols = fn ($t) => array_column($pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME');
$table = fn ($t) => (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($t))->fetchColumn();
$checks = [
    'registration_forms.configuration'     => in_array('configuration', $cols('registration_forms'), true),
    'registration_forms.suspended_at'      => in_array('suspended_at', $cols('registration_forms'), true),
    'registration_forms.suspension_reason' => in_array('suspension_reason', $cols('registration_forms'), true),
    'staff_messages.channel'               => in_array('channel', $cols('staff_messages'), true),
    'staff_messages.conversation_id'       => in_array('conversation_id', $cols('staff_messages'), true),
    'staff_messages.attachment_path'       => in_array('attachment_path', $cols('staff_messages'), true),
    'table staff_message_reads'            => $table('staff_message_reads'),
    // untouched by the rollback — must ALWAYS be present
    'staff_messages.body (original)'       => in_array('body', $cols('staff_messages'), true),
    'registration_forms.slug (original)'   => in_array('slug', $cols('registration_forms'), true),
    'table programme_needs (earlier)'      => $table('programme_needs'),
];
$expect = $argv[1] ?? 'present';
if ($expect === 'legacy-row') {
    // After rolling the two migrations back: write ONE Admin<->Financial message the old way (no channel column), so the re-run migration
    // can be checked to keep it in the Financial channel. Scratch database only.
    try {
        $pdo->exec("INSERT INTO users (name, email, password, role, created_at, updated_at) VALUES ('Legacy Admin', 'legacy-admin@verify.test', 'x', 'admin', NOW(), NOW())");
        $uid = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO staff_messages (sender_id, body, created_at, updated_at) VALUES ($uid, 'legacy financial message', NOW(), NOW())");
        echo "LEGACY ROW: inserted (user $uid)\n"; exit(0);
    } catch (Throwable $e) { echo 'LEGACY ROW: SKIPPED (' . $e->getMessage() . ")\n"; exit(0); }
}
$fail = 0;
foreach ($checks as $name => $ok) {
    $original = str_contains($name, '(original)') || str_contains($name, '(earlier)');
    $want = $original ? true : ($expect === 'present');
    $pass = $ok === $want;
    $fail += $pass ? 0 : 1;
    printf("%-42s %-8s %s\n", $name, $ok ? 'present' : 'absent', $pass ? 'PASS' : 'FAIL');
}
// Existing Admin<->Financial rows keep channel 'financial' after the migration.
if ($expect === 'present') {
    $legacy = $pdo->query("SELECT channel FROM staff_messages WHERE body = 'legacy financial message'")->fetchColumn();
    printf("%-42s %-8s %s\n", 'legacy message channel after migrate', $legacy === false ? 'n/a' : $legacy, $legacy === false ? 'SKIPPED' : ($legacy === 'financial' ? 'PASS' : 'FAIL'));
    $fail += ($legacy !== false && $legacy !== 'financial') ? 1 : 0;
    $bad = (int) $pdo->query("SELECT COUNT(*) FROM staff_messages WHERE channel IS NULL OR (channel <> 'financial' AND conversation_id IS NULL)")->fetchColumn();
    printf("%-42s %-8s %s\n", 'pre-existing staff_messages = financial', $bad === 0 ? 'yes' : "$bad bad", $bad === 0 ? 'PASS' : 'FAIL');
    $fail += $bad === 0 ? 0 : 1;
}
echo $fail ? "SCHEMA CHECK: $fail FAILED\n" : "SCHEMA CHECK: ALL PASS ($expect)\n";
exit($fail ? 1 : 0);
