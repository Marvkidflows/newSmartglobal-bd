<?php
// LOCATION: app/Services/Forms/FieldDefinitionValidator.php   (NEW — Central Form Management System)
// Normalises and validates the field list a staff member submits when building a form. It enforces that a definition can be RENDERED and VALIDATED
// safely (types, options, limits, conditions that point at earlier fields); it does not decide WHAT a form must ask — that is the Registration
// Team's and Management's call. Staff-entered regular expressions are deliberately not supported (ReDoS).

namespace App\Services\Forms;

use Illuminate\Support\Str;

final class FieldDefinitionValidator
{
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,59}$/';

    private const MAPS = [
        'applicant_name'  => ['text'],
        'applicant_email' => ['email'],
        'applicant_phone' => ['phone', 'text'],
    ];

    private const VALIDATION_KEYS = [
        'text' => ['min_length', 'max_length'], 'textarea' => ['min_length', 'max_length'],
        'number' => ['min', 'max', 'integer'], 'date' => ['min_date', 'max_date'],
        'multiselect' => ['min_items', 'max_items'], 'file' => ['allowed_ext', 'max_kb', 'max_files'],
    ];

    /**
     * @param  array<int,mixed> $input
     * @return array{0: array<int,array<string,mixed>>, 1: array<string,array<int,string>>} [normalised fields in order, errors keyed "fields.N.attr"]
     */
    public static function normalise(array $input): array
    {
        $errors = [];
        $fields = [];
        $max    = (int) config('forms.limits.max_fields', 60);

        if (count($input) > $max) {
            $errors['fields'][] = "A form can have at most {$max} fields.";
            return [[], $errors];
        }

        $types = (array) config('forms.field_types');
        $usedKeys = [];
        $mapped = [];

        foreach (array_values($input) as $i => $raw) {
            $raw = is_array($raw) ? $raw : [];
            $p = "fields.$i";
            $type  = strtolower(trim((string) ($raw['type'] ?? '')));
            $label = FormRuntime::text((string) ($raw['label'] ?? ''));

            if (! in_array($type, $types, true)) { $errors["$p.type"][] = 'Unknown field type.'; continue; }
            if ($label === '' || mb_strlen($label) > 200) { $errors["$p.label"][] = 'A label of 1–200 characters is required.'; }

            $key = strtolower(trim((string) ($raw['key'] ?? '')));
            if ($key === '') {
                $key = self::keyFromLabel($label, $i);
            }
            if (! preg_match(self::KEY_PATTERN, $key)) { $errors["$p.key"][] = 'Key must start with a letter and use only a–z, 0–9 and underscore (max 60).'; }
            if (isset($usedKeys[$key])) {
                // an auto-derived key gets a numeric suffix; an explicit duplicate is an error
                if (trim((string) ($raw['key'] ?? '')) === '') {
                    $n = 2; while (isset($usedKeys[$key . '_' . $n])) { $n++; }
                    $key = substr($key, 0, 56) . '_' . $n;
                } else {
                    $errors["$p.key"][] = 'Duplicate key.';
                }
            }
            $usedKeys[$key] = $i;

            $options = [];
            if (in_array($type, ['select', 'radio', 'multiselect'], true)) {
                foreach ((array) ($raw['options'] ?? []) as $o) {
                    $o = FormRuntime::text((string) (is_array($o) ? ($o['value'] ?? '') : $o));
                    if ($o !== '' && ! in_array($o, $options, true)) { $options[] = $o; }
                }
                if ($options === []) { $errors["$p.options"][] = 'At least one option is required.'; }
                if (count($options) > (int) config('forms.limits.max_options', 100)) { $errors["$p.options"][] = 'Too many options.'; }
                foreach ($options as $o) { if (mb_strlen($o) > 200) { $errors["$p.options"][] = 'An option is longer than 200 characters.'; break; } }
            }

            $maps = $raw['maps_to'] ?? null;
            $maps = ($maps === null || $maps === '') ? null : (string) $maps;
            if ($maps !== null) {
                if (! isset(self::MAPS[$maps]))                 { $errors["$p.maps_to"][] = 'Unknown mapping.'; }
                elseif (! in_array($type, self::MAPS[$maps], true)) { $errors["$p.maps_to"][] = "A field mapped to $maps must be of type " . implode(' or ', self::MAPS[$maps]) . '.'; }
                elseif (isset($mapped[$maps]))                  { $errors["$p.maps_to"][] = "$maps is already mapped to another field."; }
                else                                            { $mapped[$maps] = $i; }
            }

            $required = $type === 'info' ? false : (bool) filter_var($raw['required'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (in_array($maps, ['applicant_name', 'applicant_email'], true)) { $required = true; }

            $fields[] = [
                'key' => $key, 'label' => $label, 'type' => $type,
                'help_text' => self::optText($raw['help_text'] ?? null, 2000, true),
                'placeholder' => self::optText($raw['placeholder'] ?? null, 160),
                'required' => $required, 'options' => $options,
                'validation' => self::validationFor($type, (array) ($raw['validation'] ?? []), "$p.validation", $errors),
                'show_if' => isset($raw['show_if']) && is_array($raw['show_if']) && ! empty($raw['show_if']['field']) ? $raw['show_if'] : null,
                'maps_to' => $maps,
                'section' => self::optText($raw['section'] ?? null, 160),
                'sort_order' => $i * 10,
            ];
        }

        // conditions: must point at an EARLIER, answerable field; mapped contact fields can never be hidden
        foreach ($fields as $i => &$f) {
            if ($f['show_if'] === null) { continue; }
            $p = "fields.$i.show_if";
            $c = $f['show_if'];
            $src = null;
            foreach (array_slice($fields, 0, $i) as $earlier) { if ($earlier['key'] === (string) $c['field']) { $src = $earlier; } }
            $op = (string) ($c['op'] ?? 'equals');

            if ($f['maps_to'] !== null) { $errors[$p][] = 'A field mapped to the applicant name, email or phone cannot be conditional.'; $f['show_if'] = null; continue; }
            if ($src === null) { $errors[$p][] = 'A condition must refer to a field that comes earlier in the form.'; $f['show_if'] = null; continue; }
            if (in_array($src['type'], ['info', 'file'], true)) { $errors[$p][] = 'A condition cannot depend on an information block or an upload.'; $f['show_if'] = null; continue; }
            if (! in_array($op, FormRuntime::OPERATORS, true)) { $errors[$p][] = 'Unknown condition operator.'; $f['show_if'] = null; continue; }

            $value = $c['value'] ?? null;
            if (in_array($op, ['filled', 'empty'], true)) {
                $value = null;
            } elseif ($op === 'in') {
                $value = array_values(array_unique(array_map(fn ($x) => FormRuntime::text((string) $x), (array) $value)));
                if ($value === []) { $errors[$p][] = 'Provide at least one value.'; }
            } else {
                if (is_array($value) || $value === null) { $errors[$p][] = 'Provide a single value.'; $value = null; }
                elseif (! is_bool($value)) { $value = FormRuntime::text((string) $value); }
            }
            if ($src['options'] !== [] && $value !== null && $op !== 'filled' && $op !== 'empty') {
                foreach ((array) $value as $v) {
                    if (! in_array((string) $v, $src['options'], true)) { $errors[$p][] = "\"$v\" is not an option of the field it depends on."; break; }
                }
            }
            $f['show_if'] = ['field' => $src['key'], 'op' => $op, 'value' => $value];
        }
        unset($f);

        return [$fields, $errors];
    }

    private static function keyFromLabel(string $label, int $i): string
    {
        $k = Str::slug($label, '_');
        $k = preg_replace('/[^a-z0-9_]/', '', strtolower($k)) ?? '';
        if ($k === '') { $k = 'field_' . ($i + 1); }
        if (! preg_match('/^[a-z]/', $k)) { $k = 'f_' . $k; }
        return substr($k, 0, 60);
    }

    private static function optText(mixed $v, int $max, bool $multiline = false): ?string
    {
        if ($v === null) { return null; }
        $s = FormRuntime::text((string) $v, $multiline);
        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    /** @param array<string,array<int,string>> $errors */
    private static function validationFor(string $type, array $in, string $path, array &$errors): array
    {
        $allowed = self::VALIDATION_KEYS[$type] ?? [];
        $out = [];

        foreach (['min_length', 'max_length', 'min_items', 'max_items', 'max_kb', 'max_files'] as $k) {
            if (in_array($k, $allowed, true) && isset($in[$k]) && $in[$k] !== '') {
                if (! is_numeric($in[$k]) || (int) $in[$k] < 0 || (int) $in[$k] != $in[$k]) { $errors["$path.$k"][] = 'Must be a whole number of 0 or more.'; continue; }
                $out[$k] = (int) $in[$k];
            }
        }
        foreach (['min', 'max'] as $k) {
            if (in_array($k, $allowed, true) && isset($in[$k]) && $in[$k] !== '') {
                if (! is_numeric($in[$k])) { $errors["$path.$k"][] = 'Must be a number.'; continue; }
                $out[$k] = $in[$k] + 0;
            }
        }
        if (in_array('integer', $allowed, true)) { $out['integer'] = (bool) filter_var($in['integer'] ?? false, FILTER_VALIDATE_BOOLEAN); }
        foreach (['min_date', 'max_date'] as $k) {
            if (in_array($k, $allowed, true) && ! empty($in[$k])) {
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in[$k]) || strtotime((string) $in[$k]) === false) { $errors["$path.$k"][] = 'Use the format YYYY-MM-DD.'; continue; }
                $out[$k] = (string) $in[$k];
            }
        }

        if ($type === 'file') {
            $global = array_keys((array) config('forms.files.types'));
            $ext = array_values(array_unique(array_map('strtolower', array_map('strval', (array) ($in['allowed_ext'] ?? [])))));
            foreach ($ext as $e) { if (! in_array($e, $global, true)) { $errors["$path.allowed_ext"][] = "\"$e\" is not an allowed file type."; } }
            if ($ext !== []) { $out['allowed_ext'] = $ext; }
            if (isset($out['max_kb']) && ($out['max_kb'] < 1 || $out['max_kb'] > (int) config('forms.files.max_kb'))) { $errors["$path.max_kb"][] = 'Exceeds the system limit of ' . config('forms.files.max_kb') . ' KB.'; }
            if (isset($out['max_files']) && ($out['max_files'] < 1 || $out['max_files'] > (int) config('forms.files.max_files_per_field'))) { $errors["$path.max_files"][] = 'Must be between 1 and ' . config('forms.files.max_files_per_field') . '.'; }
        }
        if (isset($out['min_length'], $out['max_length']) && $out['min_length'] > $out['max_length']) { $errors["$path.min_length"][] = 'Minimum length is larger than the maximum.'; }
        if (isset($out['min'], $out['max']) && $out['min'] > $out['max']) { $errors["$path.min"][] = 'Minimum is larger than the maximum.'; }
        if (isset($out['min_items'], $out['max_items']) && $out['min_items'] > $out['max_items']) { $errors["$path.min_items"][] = 'Minimum is larger than the maximum.'; }
        if (isset($out['min_date'], $out['max_date']) && $out['min_date'] > $out['max_date']) { $errors["$path.min_date"][] = 'Earliest date is after the latest date.'; }

        return $out;
    }
}
