<?php
// LOCATION: app/Http/Controllers/Forms/StaffFormMediaController.php   (NEW — Central Form Management System)
// Flyer / banner library for the Registration Team. Upload, rename, describe, archive; selecting which image a form uses is a form setting.
// Nothing is deleted.

namespace App\Http\Controllers\Forms;

use App\Http\Controllers\Controller;
use App\Models\RegistrationFormMedia;
use App\Services\Forms\FormMediaService;
use App\Services\Forms\FormPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffFormMediaController extends Controller
{
    public function __construct(private FormMediaService $media) {}

    public function index(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'view_forms');

        $q = RegistrationFormMedia::query();
        if (! $request->boolean('include_archived')) { $q->whereNull('archived_at'); }
        if ($k = $request->query('kind'))            { $q->where('kind', $k); }

        return response()->json(['data' => $q->orderByDesc('is_original')->orderBy('id')->limit(300)->get()->map->present()->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'edit_forms');
        $request->validate(['file' => 'required|file', 'name' => 'nullable|string|max:160', 'alt_text' => 'nullable|string|max:255', 'kind' => 'nullable|string|max:20']);

        $m = $this->media->upload($request->file('file'), $request->user(), $request->only(['name', 'alt_text', 'kind']));

        return response()->json(['data' => $m->present()], 201);
    }

    public function update(Request $request, RegistrationFormMedia $media): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'edit_forms');

        return response()->json(['data' => $this->media->update($media, $request->only(['name', 'alt_text', 'kind']))->present()]);
    }

    public function archive(Request $request, RegistrationFormMedia $media): JsonResponse
    {
        FormPermissions::authorize($request->user(), 'edit_forms');

        return response()->json(['data' => $this->media->archive($media)->present()]);
    }
}
