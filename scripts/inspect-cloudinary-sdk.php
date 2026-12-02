<?php
// LOCATION: scripts/inspect-cloudinary-sdk.php
//
//   php scripts/inspect-cloudinary-sdk.php
//
// Prints the INSTALLED cloudinary/cloudinary_php version and the exact signatures of the SDK methods applicant-document storage depends on, so a developer can
// confirm them before the real-account self-test. Prints method names/signatures only: no credentials are read. Exit code 1 if any required method is missing.
// (composer.lock pins cloudinary/cloudinary_php 3.1.3; this script exists because that could not be checked when the integration was written.)

require __DIR__ . '/../vendor/autoload.php';

$need = [\Cloudinary\Api\Upload\UploadApi::class => ['upload', 'privateDownloadUrl', 'destroy'], \Cloudinary\Api\Admin\AdminApi::class => ['asset']];
$missing = 0;
echo 'cloudinary/cloudinary_php: ' . (\Composer\InstalledVersions::getPrettyVersion('cloudinary/cloudinary_php') ?? 'not installed') . PHP_EOL;
foreach ($need as $class => $methods) {
    if (!class_exists($class)) { echo "MISSING CLASS $class\n"; $missing++; continue; }
    foreach ($methods as $m) {
        if (!method_exists($class, $m)) { echo "MISSING $class::$m\n"; $missing++; continue; }
        $r = new ReflectionMethod($class, $m);
        echo "$class::$m(" . implode(', ', array_map(fn ($p) => ($p->getType() ? $p->getType() . ' ' : '') . '$' . $p->getName() . ($p->isOptional() ? ' = ...' : ''), $r->getParameters())) . ")\n";
    }
}
exit($missing ? 1 : 0);
