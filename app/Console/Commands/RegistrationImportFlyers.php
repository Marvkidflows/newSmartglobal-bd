<?php
// LOCATION: app/Console/Commands/RegistrationImportFlyers.php   (NEW — Central Form Management System)
//
// Registers the ORIGINAL flyers supplied by Management (database/assets/registration-flyers + flyers.json) in the flyer/banner library so the Registration
// Team can attach them to forms from the workspace — no developer or source change involved. It copies the files unmodified to the media disk and
// creates library rows only. It NEVER creates, publishes or fills in a form (what a form asks is for the Registration Team and Management), and it is
// idempotent: an image already in the library (same SHA-256) is skipped. Nothing is deleted or overwritten.

namespace App\Console\Commands;

use App\Services\Forms\FormMediaService;
use Illuminate\Console\Command;

class RegistrationImportFlyers extends Command
{
    protected $signature = 'registration:import-flyers {--dir= : directory containing flyers.json (default: config forms.media.originals_path)}';
    protected $description = 'Import the original Management flyers into the form flyer/banner library (idempotent; creates no forms).';

    public function handle(FormMediaService $media): int
    {
        $dir = $this->option('dir') ?: base_path((string) config('forms.media.originals_path'));

        try {
            $r = $media->importOriginals((string) $dir);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Imported {$r['imported']}, already present {$r['skipped']}.");
        foreach ($r['missing'] as $m) {
            $this->warn("Not imported: {$m}");
        }

        return $r['missing'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
