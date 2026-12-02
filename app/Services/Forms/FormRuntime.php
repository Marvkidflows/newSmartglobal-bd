<?php
// LOCATION: app/Services/Forms/FormRuntime.php   (NEW — Central Form Management System)
//
// The pure, database-free engine for a form definition: conditional questions, per-type validation, answer clean-up. It works on PLAIN ARRAYS
// (RegistrationFormField::definition() or a stored fields_snapshot), so an old application can always be re-read against the form as it was.
// The server is authoritative: a hidden field's answer is discarded and its "required" is not enforced, whatever the client sent.

namespace App\Services\Forms;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class FormRuntime
{
    public const OPERATORS = ['equals', 'not_equals', 'in', 'filled', 'empty'];

    /** Value normalised for comparisons in conditions. */
    private static function comparable(mixed $v): array|string
    {
        if (is_array($v)) {
            return array_values(array_map(fn ($x) => self::scalar($x), $v));
        }
        return self::scalar($v);
    }

    private static function scalar(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        return $v === null ? '' : trim((string) $v);
    }

    /** @param array<string,mixed> $answers value of every field key evaluated so far (hidden fields = null) */
    public static function conditionHolds(?array $cond, array $answers): bool
    {
        if (! $cond || empty($cond['field'])) {
            return true;
        }

        $src    = self::comparable($answers[$cond['field']] ?? null);
        $op     = $cond['op'] ?? 'equals';
        $filled = is_array($src) ? count($src) > 0 : $src !== '';
        $value  = $cond['value'] ?? null;

        return match ($op) {
            'filled'     => $filled,
            'empty'      => ! $filled,
            'equals'     => is_array($src) ? in_array(self::scalar($value), $src, true) : $src === self::scalar($value),
            'not_equals' => is_array($src) ? ! in_array(self::scalar($value), $src, true) : $src !== self::scalar($value),
            'in'         => (function () use ($src, $value) {
                $list = array_map(fn ($x) => self::scalar($x), (array) $value);
                return is_array($src) ? count(array_intersect($src, $list)) > 0 : in_array($src, $list, true);
            })(),
            default      => true,   // unknown operator cannot be saved (definitions are validated); show the field rather than silently hide it
        };
    }

    /**
     * Fields that apply to this applicant, in order. A field depending on a hidden field sees that field as empty.
     *
     * @param  array<int,array<string,mixed>> $fields
     * @param  array<string,mixed>            $answers
     * @return array<int,array<string,mixed>>
     */
    public static function visibleFields(array $fields, array $answers): array
    {
        usort($fields, fn ($a, $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0));

        $effective = [];
        $visible   = [];
        foreach ($fields as $f) {
            if (self::conditionHolds($f['show_if'] ?? null, $effective)) {
                $visible[] = $f;
                $effective[$f['key']] = $answers[$f['key']] ?? null;
            } else {
                $effective[$f['key']] = null;
            }
        }

        return $visible;
    }

    /** @return array{0: array, 1: array|null} [rules for answers.key, rules for answers.key.* or null] */
    public static function rulesFor(array $f): array
    {
        $required = ! empty($f['required']);
        $v        = $f['validation'] ?? [];
        $base     = $required ? ['required'] : ['nullable'];
        $options  = array_values(array_map('strval', (array) ($f['options'] ?? [])));
        $each     = null;

        switch ($f['type']) {
            case 'text':
                $rules = array_merge($base, ['string', 'max:' . (int) ($v['max_length'] ?? config('forms.limits.text_max', 255))]);
                if (! empty($v['min_length'])) { $rules[] = 'min:' . (int) $v['min_length']; }
                break;
            case 'textarea':
                $rules = array_merge($base, ['string', 'max:' . (int) ($v['max_length'] ?? config('forms.limits.textarea_max', 5000))]);
                if (! empty($v['min_length'])) { $rules[] = 'min:' . (int) $v['min_length']; }
                break;
            case 'email':
                $rules = array_merge($base, ['string', 'email:rfc', 'max:190']);
                break;
            case 'phone':
                $rules = array_merge($base, ['string', 'regex:/^[0-9+()\-\s.]{6,30}$/']);
                break;
            case 'number':
                $rules = array_merge($base, ['numeric']);
                if (! empty($v['integer']))      { $rules[] = 'integer'; }
                if (isset($v['min']) && $v['min'] !== '') { $rules[] = 'min:' . $v['min']; }
                if (isset($v['max']) && $v['max'] !== '') { $rules[] = 'max:' . $v['max']; }
                break;
            case 'date':
                $rules = array_merge($base, ['date_format:Y-m-d']);
                if (! empty($v['min_date'])) { $rules[] = 'after_or_equal:' . $v['min_date']; }
                if (! empty($v['max_date'])) { $rules[] = 'before_or_equal:' . $v['max_date']; }
                break;
            case 'select':
            case 'radio':
                $rules = array_merge($base, ['string', Rule::in($options)]);
                break;
            case 'multiselect':
                $rules = array_merge($base, ['array']);
                if (! empty($v['min_items'])) { $rules[] = 'min:' . (int) $v['min_items']; }
                if (! empty($v['max_items'])) { $rules[] = 'max:' . (int) $v['max_items']; }
                $each = ['string', Rule::in($options)];
                break;
            case 'checkbox':
                $rules = $required ? ['accepted'] : ['nullable', 'boolean'];
                break;
            default:   // file, info: not answered through `answers`
                $rules = ['prohibited'];
        }

        return [$rules, $each];
    }

    /**
     * Validate an applicant's answers against a definition.
     *
     * @param  array<int,array<string,mixed>> $fields
     * @return array{0: array<string,mixed>, 1: array<string,array<int,string>>, 2: array<int,array<string,mixed>>} [clean answers, errors keyed "answers.key", visible fields]
     */
    public static function validate(array $fields, mixed $input): array
    {
        $answers = is_array($input) ? $input : [];
        $visible = self::visibleFields($fields, $answers);

        $rules = []; $names = [];
        foreach ($visible as $f) {
            if (in_array($f['type'], ['file', 'info'], true)) {
                continue;
            }
            [$r, $each] = self::rulesFor($f);
            $rules['answers.' . $f['key']] = $r;
            $names['answers.' . $f['key']] = $f['label'];
            if ($each) {
                $rules['answers.' . $f['key'] . '.*'] = $each;
                $names['answers.' . $f['key'] . '.*'] = $f['label'];
            }
        }

        $validator = Validator::make(['answers' => $answers], $rules, [], $names);
        if ($validator->fails()) {
            return [[], $validator->errors()->toArray(), $visible];
        }

        $clean = [];
        foreach ($visible as $f) {
            if (in_array($f['type'], ['file', 'info'], true)) {
                continue;
            }
            $value = self::clean($f, $answers[$f['key']] ?? null);
            if ($value !== null) {
                $clean[$f['key']] = $value;
            }
        }

        return [$clean, [], $visible];
    }

    /** Normalise one validated value for storage. Returns null for "not answered". */
    public static function clean(array $f, mixed $raw): mixed
    {
        switch ($f['type']) {
            case 'checkbox':
                return filter_var($raw, FILTER_VALIDATE_BOOLEAN) ? true : ($raw === null || $raw === '' ? null : false);
            case 'number':
                if ($raw === null || $raw === '') { return null; }
                return str_contains((string) $raw, '.') ? (float) $raw : (int) $raw;
            case 'multiselect':
                $list = array_values(array_unique(array_map('strval', (array) $raw)));
                return $list === [] ? null : $list;
            default:
                if ($raw === null) { return null; }
                $s = self::text((string) $raw, $f['type'] === 'textarea');
                return $s === '' ? null : $s;
        }
    }

    /** Strip tags and control characters (kept: tab, and newlines for textareas). */
    public static function text(string $s, bool $multiline = false): string
    {
        $s = strip_tags($s);
        $s = preg_replace($multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', $s) ?? '';
        return trim($s);
    }
}
