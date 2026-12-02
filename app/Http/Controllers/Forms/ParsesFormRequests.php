<?php
// LOCATION: app/Http/Controllers/Forms/ParsesFormRequests.php   (NEW — Central Form Management System)

namespace App\Http\Controllers\Forms;

use App\Models\RegistrationForm;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

trait ParsesFormRequests
{
    /** `answers` may arrive as a nested array (multipart `answers[key]`) or as a JSON string. */
    protected function answers(Request $request): array
    {
        $a = $request->input('answers', []);
        if (is_string($a)) {
            $d = json_decode($a, true);
            $a = is_array($d) ? $d : [];
        }

        return is_array($a) ? $a : [];
    }

    /** Client-generated id of ONE form-fill, resent unchanged on every retry. Anything that is not a plain 16–36 character token is ignored. */
    protected function submissionKey(Request $request): ?string
    {
        $k = $request->input('submission_key');

        return is_string($k) && preg_match('/^[A-Za-z0-9\-]{16,36}$/', $k) === 1 ? $k : null;
    }

    /** @return array<string,array<int,\Illuminate\Http\UploadedFile>> field key => files */
    protected function uploads(Request $request): array
    {
        $out = [];
        foreach ((array) ($request->allFiles()['files'] ?? []) as $key => $v) {
            $out[(string) $key] = is_array($v) ? array_values(Arr::flatten($v)) : [$v];
        }

        return $out;
    }

    /** @return array<int,\Illuminate\Http\UploadedFile> */
    protected function flatFiles(Request $request): array
    {
        return array_values(Arr::flatten((array) ($request->allFiles()['files'] ?? [])));
    }

    protected function receipt(RegistrationForm $form, array $result): array
    {
        return [
            'reference' => $result['submission']->reference, 'access_token' => $result['token'], 'status' => 'submitted', 'form_title' => $form->title,
            'message' => $form->confirmation_message ?: 'Your application has been received. Keep your reference and access code: you need them to check progress or to answer a request for information.',
        ];
    }

    /** Honeypot answer: looks like success, stores nothing. */
    protected function fakeReceipt(RegistrationForm $form): array
    {
        return [
            'reference' => 'SSI-APP-' . strtoupper(Str::random(8)), 'access_token' => bin2hex(random_bytes(16)), 'status' => 'submitted', 'form_title' => $form->title,
            'message' => 'Your application has been received.',
        ];
    }
}
