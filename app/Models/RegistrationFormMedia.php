<?php
// LOCATION: app/Models/RegistrationFormMedia.php   (NEW — Central Form Management System)
// A flyer / banner image in the library. Public marketing material (unlike applicant documents). Never hard-deleted by the application:
// a replacement is a new row; archiving hides a row from the picker.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class RegistrationFormMedia extends Model
{
    protected $table = 'registration_form_media';
    protected $guarded = ['id'];
    protected $casts = ['is_original' => 'boolean', 'size_bytes' => 'integer', 'archived_at' => 'datetime'];

    public function url(): ?string
    {
        try {
            return Storage::disk($this->disk)->url($this->path);
        } catch (\Throwable) {
            return null;
        }
    }

    public function present(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'kind' => $this->kind, 'alt_text' => $this->alt_text, 'url' => $this->url(),
            'width' => $this->width, 'height' => $this->height, 'is_original' => $this->is_original, 'archived' => $this->archived_at !== null,
            'original_name' => $this->original_name, 'size_bytes' => $this->size_bytes, 'source_note' => $this->source_note,
        ];
    }
}
