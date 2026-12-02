<?php
// LOCATION: app/Models/RegistrationFormField.php   (NEW — Central Form Management System)

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistrationFormField extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['required' => 'boolean', 'options' => 'array', 'validation' => 'array', 'show_if' => 'array', 'sort_order' => 'integer'];

    public function form(): BelongsTo { return $this->belongsTo(RegistrationForm::class, 'form_id'); }

    /** The plain-array shape used for rendering, validation and version snapshots. */
    public function definition(): array
    {
        return [
            'key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'help_text' => $this->help_text, 'placeholder' => $this->placeholder,
            'required' => (bool) $this->required, 'options' => $this->options ?? [], 'validation' => $this->validation ?? [], 'show_if' => $this->show_if,
            'maps_to' => $this->maps_to, 'section' => $this->section, 'sort_order' => (int) $this->sort_order,
        ];
    }
}
