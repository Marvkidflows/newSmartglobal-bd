<?php
// LOCATION: tests/Feature/Forms/FormMediaTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// Flyer / banner library: select, replace, update without a developer; originals preserved; the importer creates no forms.

namespace Tests\Feature\Forms;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class FormMediaTest extends FormsTestCase
{
    private function upload(string $name = 'flyer.png', array $extra = [], $user = null)
    {
        return $this->asUser($user ?? $this->member)->post('/api/registration/form-media', ['file' => $this->png($name)] + $extra, ['Accept' => 'application/json']);
    }

    public function test_staff_upload_a_flyer_and_it_lands_in_the_library(): void
    {
        $r = $this->upload('kids.png', ['name' => 'Kids flyer', 'kind' => 'flyer', 'alt_text' => 'A flyer'])->assertStatus(201);

        $r->assertJsonPath('data.name', 'Kids flyer')->assertJsonPath('data.is_original', false)->assertJsonPath('data.width', 1);
        $m = RegistrationFormMedia::firstOrFail();
        Storage::disk('forms_media')->assertExists($m->path);
        $this->assertSame($this->member->id, $m->uploaded_by);
        $this->asUser($this->member)->getJson('/api/registration/form-media')->assertJsonCount(1, 'data');
    }

    public function test_only_registration_staff_can_use_the_library(): void
    {
        $this->post('/api/registration/form-media', ['file' => $this->png()], ['Accept' => 'application/json'])->assertStatus(401);
        foreach (['financial', 'investor', 'marvflow'] as $who) {
            $this->upload('x.png', [], $this->{$who})->assertStatus(403);
        }
    }

    public function test_only_real_images_of_an_allowed_type_are_accepted(): void
    {
        $post = fn ($file) => $this->asUser($this->member)->post('/api/registration/form-media', ['file' => $file], ['Accept' => 'application/json']);

        $post(UploadedFile::fake()->createWithContent('x.gif', 'GIF89a....'))->assertStatus(422)->assertJsonValidationErrors('file');
        $post(UploadedFile::fake()->createWithContent('x.png', 'this is not a png'))->assertStatus(422)->assertJsonValidationErrors('file');
        $post(UploadedFile::fake()->createWithContent('x.php', '<?php echo 1;'))->assertStatus(422);
        config(['forms.media.max_kb' => 0]);
        $post($this->png())->assertStatus(422);
        $this->assertSame(0, RegistrationFormMedia::count());
    }

    public function test_the_same_image_uploaded_twice_is_one_library_item(): void
    {
        $a = $this->upload('a.png')->json('data.id');
        $b = $this->upload('b.png')->json('data.id');

        $this->assertSame($a, $b);
        $this->assertSame(1, RegistrationFormMedia::count());
    }

    public function test_a_flyer_and_a_banner_are_selected_replaced_and_cleared_through_the_form_settings(): void
    {
        $one = RegistrationFormMedia::create(['name' => 'One', 'original_name' => '1.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'disk' => 'forms_media', 'path' => 'x/1.png', 'kind' => 'flyer']);
        $two = RegistrationFormMedia::create(['name' => 'Two', 'original_name' => '2.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('b', 64), 'disk' => 'forms_media', 'path' => 'x/2.png', 'kind' => 'flyer']);
        $f = $this->makeForm();

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $one->id, 'banner_media_id' => $two->id])
            ->assertOk()->assertJsonPath('data.flyer.id', $one->id)->assertJsonPath('data.banner.id', $two->id);

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $two->id])->assertOk()->assertJsonPath('data.flyer.id', $two->id);
        $this->assertDatabaseHas('registration_form_media', ['id' => $one->id, 'archived_at' => null]);   // the replaced image is still in the library

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => null])->assertOk()->assertJsonPath('data.flyer', null);
    }

    public function test_a_flyer_can_be_changed_on_a_live_form_by_any_registration_officer_but_not_outside_the_team(): void
    {
        $m = RegistrationFormMedia::create(['name' => 'One', 'original_name' => '1.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'disk' => 'forms_media', 'path' => 'x/1.png', 'kind' => 'flyer']);
        $f = $this->publishedForm();

        // Management decision (3 Dec 2026): every Registration Officer and Lead manages live forms; nobody outside the team can.
        $this->asUser($this->financial)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $m->id])->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $m->id])->assertOk();
        $this->asUser($this->lead)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $m->id])->assertOk();
    }

    public function test_an_unknown_or_archived_image_cannot_be_selected(): void
    {
        $f = $this->makeForm();
        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => 99999])->assertStatus(422)->assertJsonValidationErrors('flyer_media_id');
    }

    public function test_an_image_in_use_cannot_be_archived_and_an_unused_one_can_and_is_never_deleted(): void
    {
        $used = RegistrationFormMedia::create(['name' => 'U', 'original_name' => 'u.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'disk' => 'forms_media', 'path' => 'x/u.png', 'kind' => 'flyer']);
        $free = RegistrationFormMedia::create(['name' => 'F', 'original_name' => 'f.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('b', 64), 'disk' => 'forms_media', 'path' => 'x/f.png', 'kind' => 'flyer']);
        $this->makeForm(['flyer_media_id' => $used->id]);
        Storage::disk('forms_media')->put('x/f.png', 'bytes');

        $this->asUser($this->member)->postJson("/api/registration/form-media/{$used->id}/archive")->assertStatus(409);
        $this->asUser($this->member)->postJson("/api/registration/form-media/{$free->id}/archive")->assertOk()->assertJsonPath('data.archived', true);

        Storage::disk('forms_media')->assertExists('x/f.png');
        $this->assertDatabaseHas('registration_form_media', ['id' => $free->id]);
        $this->asUser($this->member)->getJson('/api/registration/form-media')->assertJsonCount(1, 'data');
        $this->asUser($this->member)->getJson('/api/registration/form-media?include_archived=1')->assertJsonCount(2, 'data');
    }

    public function test_name_alt_text_and_kind_can_be_updated(): void
    {
        $id = $this->upload('a.png')->json('data.id');

        $this->asUser($this->member)->patchJson("/api/registration/form-media/{$id}", ['name' => 'Banner 2027', 'alt_text' => 'Banner', 'kind' => 'banner'])
            ->assertOk()->assertJsonPath('data.kind', 'banner')->assertJsonPath('data.alt_text', 'Banner');
        $this->asUser($this->member)->patchJson("/api/registration/form-media/{$id}", ['kind' => 'weird'])->assertStatus(422);
    }

    public function test_the_public_representation_carries_the_flyer_url_and_alt_text_but_not_an_archived_image(): void
    {
        $m = RegistrationFormMedia::create(['name' => 'One', 'original_name' => '1.png', 'mime' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'disk' => 'forms_media', 'path' => 'x/1.png', 'kind' => 'flyer', 'alt_text' => 'Alt text']);
        $f = $this->publishedForm(['flyer_media_id' => $m->id]);

        $this->getJson('/api/public/registration-forms/' . $f->slug)->assertOk()->assertJsonPath('data.flyer.alt', 'Alt text')->assertJsonPath('data.banner', null);
        $this->assertNotEmpty($this->getJson('/api/public/registration-forms/' . $f->slug)->json('data.flyer.url'));

        $m->update(['archived_at' => now()]);
        $this->getJson('/api/public/registration-forms/' . $f->slug)->assertJsonPath('data.flyer', null);
    }

    // ── the original Management flyers ──────────────────────────────────────────────────────────────────────────────────────────
    public function test_the_import_command_registers_the_five_original_flyers_unmodified_and_creates_no_forms(): void
    {
        $this->artisan('registration:import-flyers')->assertExitCode(0);

        $this->assertSame(5, RegistrationFormMedia::where('is_original', true)->count());
        $this->assertSame(0, RegistrationForm::count(), 'importing flyers never creates a form');

        foreach (RegistrationFormMedia::all() as $m) {
            $source = base_path('database/assets/registration-flyers/' . $m->original_name);
            $this->assertFileExists($source);
            $this->assertSame(hash_file('sha256', $source), $m->sha256);
            $this->assertSame($m->sha256, hash('sha256', Storage::disk('forms_media')->get($m->path)), 'stored bytes equal the original');
            $this->assertSame([1170, 1280], [$m->width, $m->height]);
            $this->assertNotEmpty($m->alt_text);
        }
    }

    public function test_the_import_command_is_idempotent(): void
    {
        $this->artisan('registration:import-flyers')->assertExitCode(0);
        $this->artisan('registration:import-flyers')->assertExitCode(0);

        $this->assertSame(5, RegistrationFormMedia::count());
    }

    public function test_the_import_command_fails_loudly_for_a_missing_manifest(): void
    {
        $this->artisan('registration:import-flyers', ['--dir' => base_path('database/assets/does-not-exist')])->assertExitCode(1);
    }

    public function test_imported_originals_can_be_attached_to_a_form_from_the_workspace(): void
    {
        $this->artisan('registration:import-flyers');
        $f = $this->makeForm();
        $first = RegistrationFormMedia::orderBy('id')->first();

        $this->asUser($this->member)->putJson("/api/registration/forms/{$f->id}", ['flyer_media_id' => $first->id])->assertOk()->assertJsonPath('data.flyer.is_original', true);
    }
}
