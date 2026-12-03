<?php
// LOCATION: app/Http/Controllers/Registration/RegistrationMessageController.php   (Dec 2026 — Admin <-> Registration Team messaging)
//
// Internal staff messaging between Management (admin) and the Registration Team. It REUSES the existing staff_messages table (the Admin <->
// Financial channel) with channel = 'registration'; the Admin <-> Financial channel is untouched (StaffMessageController only reads channel
// 'financial'). Separate from applicant <-> staff messaging (form application events) and from MarvFlow (team_requests / marvflow_messages).
//
// Mounted at /api/registration/staff-messages (middleware auth:sanctum + staff.active + registration.team: registration_member, registration_lead,
// admin). The SAME endpoints serve both sides; the side is the logged-in user's role:
//   Management (admin)       starts conversations to the whole Registration Team or to one officer; sees every registration conversation.
//   registration_lead        starts conversations to Management; sees every registration conversation (supervision).
//   registration_member      starts conversations to Management; sees conversations they started, ones addressed to the whole team, and ones
//                            addressed to them. Anything else answers 404 (never 403, so existence is not disclosed).
// A conversation can be linked to a form or a form application (context). Plain text only (escaped by React); one optional private attachment.

namespace App\Http\Controllers\Registration;

use App\Http\Controllers\Controller;
use App\Models\RegistrationForm;
use App\Models\RegistrationFormSubmission;
use App\Models\StaffMessage;
use App\Models\User;
use App\Notifications\RegistrationAlertNotification;
use App\Services\TeamAttachmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegistrationMessageController extends Controller
{
    private const CHANNEL = 'registration';
    private const TEAM_ROLES = ['registration_member', 'registration_lead'];
    public const KINDS = ['message' => 'Message', 'instruction' => 'Instruction', 'correction' => 'Correction', 'announcement' => 'Announcement'];
    private const IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    // ── visibility ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function isManagement(User $u): bool { return $u->role === 'admin'; }

    /** Root messages (one per conversation) this user may see. */
    private function visibleRoots(User $u): Builder
    {
        $q = StaffMessage::query()->where('channel', self::CHANNEL)->whereColumn('conversation_id', 'id');
        if ($this->isManagement($u) || $u->role === 'registration_lead') {
            return $q;
        }
        return $q->where(fn ($w) => $w->where('sender_id', $u->id)->orWhere('recipient_scope', 'registration_team')
            ->orWhere(fn ($m) => $m->where('recipient_scope', 'member')->where('recipient_id', $u->id)));
    }

    private function root(User $u, int $id): StaffMessage
    {
        $root = $this->visibleRoots($u)->whereKey($id)->first();
        abort_unless($root, 404, 'Conversation not found.');
        return $root;
    }

    // ── endpoints ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** GET /registration/staff-messages/recipients — who this user may start a conversation with. */
    public function recipients(Request $request): JsonResponse
    {
        $u = $request->user();
        if (! $this->isManagement($u)) {
            $available = User::where('role', 'admin')->where('status', 'active')->exists();
            return response()->json(['data' => [['value' => 'management', 'label' => 'Management (Admin)', 'available' => $available]], 'kinds' => self::KINDS]);
        }
        $team = User::whereIn('role', self::TEAM_ROLES)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'role']);
        $out = [['value' => 'registration_team', 'label' => 'Whole Registration Team', 'available' => $team->isNotEmpty()]];
        foreach ($team as $m) {
            $out[] = ['value' => 'member:' . $m->id, 'label' => $m->name . ' (' . ($m->role === 'registration_lead' ? 'Registration Lead' : 'Registration Officer') . ')', 'available' => true];
        }
        return response()->json(['data' => $out, 'kinds' => self::KINDS]);
    }

    /** GET /registration/staff-messages — conversations, newest activity first. ?unread=1, ?context_type=form&context_id=5 */
    public function index(Request $request): JsonResponse
    {
        $u = $request->user();
        $q = $this->visibleRoots($u);
        if (in_array($request->query('context_type'), ['form', 'application'], true) && ctype_digit((string) $request->query('context_id'))) {
            $q->where('context_type', $request->query('context_type'))->where('context_id', (int) $request->query('context_id'));
        }
        $roots = $q->with('sender:id,name,role')->get();
        $ids = $roots->pluck('id')->all();

        $stats = StaffMessage::where('channel', self::CHANNEL)->whereIn('conversation_id', $ids)
            ->selectRaw('conversation_id, count(*) as n, max(id) as last_id, max(created_at) as last_at')->groupBy('conversation_id')->get()->keyBy('conversation_id');
        $reads = DB::table('staff_message_reads')->where('user_id', $u->id)->whereIn('conversation_id', $ids)->pluck('last_read_message_id', 'conversation_id');
        $unread = $this->unreadByConversation($u, $ids, $reads->all());
        $last = StaffMessage::with('sender:id,name,role')->whereIn('id', $stats->pluck('last_id')->all())->get()->keyBy('conversation_id');

        $rows = $roots->map(function (StaffMessage $r) use ($stats, $unread, $last) {
            $st = $stats[$r->id] ?? null;
            $l = $last[$r->id] ?? $r;
            return $this->summary($r) + [
                'messages_count' => (int) ($st->n ?? 1),
                'unread' => (int) ($unread[$r->id] ?? 0),
                'last_message_at' => optional($l->created_at)->toIso8601String(),
                'last_sender_name' => $l->sender->name ?? 'Unknown',
                'last_preview' => Str::limit((string) $l->body, 120),
            ];
        })->sortByDesc('last_message_at')->values();

        if ($request->boolean('unread')) {
            $rows = $rows->filter(fn ($r) => $r['unread'] > 0)->values();
        }

        return response()->json(['data' => $rows->all(), 'unread_total' => $rows->sum('unread'), 'is_management' => $this->isManagement($u)]);
    }

    /** GET /registration/staff-messages/unread-count — for the navigation badge. */
    public function unreadCount(Request $request): JsonResponse
    {
        $u = $request->user();
        $ids = $this->visibleRoots($u)->pluck('id')->all();
        $reads = DB::table('staff_message_reads')->where('user_id', $u->id)->whereIn('conversation_id', $ids)->pluck('last_read_message_id', 'conversation_id')->all();
        $unread = $this->unreadByConversation($u, $ids, $reads);

        return response()->json(['unread' => array_sum($unread), 'conversations' => count(array_filter($unread))]);
    }

    /** GET /registration/staff-messages/{id} — the conversation; opening it marks it read for this user only. */
    public function show(Request $request, int $id): JsonResponse
    {
        $u = $request->user();
        $root = $this->root($u, $id);
        $messages = StaffMessage::with('sender:id,name,role')->where('channel', self::CHANNEL)->where('conversation_id', $root->id)->orderBy('id')->get();
        $this->markRead($u, $root->id, (int) $messages->max('id'));

        return response()->json(['data' => $this->summary($root->loadMissing('sender:id,name,role')) + [
            'messages' => $messages->map(fn (StaffMessage $m) => $this->message($m, $root))->values()->all(),
        ]]);
    }

    /** POST /registration/staff-messages — start a conversation. */
    public function store(Request $request): JsonResponse
    {
        $u = $request->user();
        $v = $request->validate([
            'subject'      => ['required', 'string', 'max:150'],
            'body'         => ['required', 'string', 'max:5000'],
            'kind'         => ['nullable', 'in:' . implode(',', array_keys(self::KINDS))],
            'recipient'    => ['nullable', 'string', 'max:40'],
            'context_type' => ['nullable', 'in:form,application'],
            'context_id'   => ['nullable', 'integer', 'min:1'],
            'attachment'   => ['nullable', 'file'],
        ]);

        [$scope, $recipientId] = $this->resolveRecipient($u, (string) ($v['recipient'] ?? ''));
        [$ctxType, $ctxId] = $this->resolveContext($v['context_type'] ?? null, isset($v['context_id']) ? (int) $v['context_id'] : null);
        $file = $this->checkedAttachment($request->file('attachment'));

        $msg = DB::transaction(function () use ($u, $v, $scope, $recipientId, $ctxType, $ctxId, $file) {
            $m = StaffMessage::create([
                'channel' => self::CHANNEL, 'sender_id' => $u->id, 'subject' => $this->plain($v['subject'], 150), 'body' => $this->plain($v['body'], 5000),
                'kind' => $v['kind'] ?? 'message', 'recipient_scope' => $scope, 'recipient_id' => $recipientId, 'context_type' => $ctxType, 'context_id' => $ctxId,
            ]);
            $m->forceFill(['conversation_id' => $m->id])->save();
            if ($file) {
                $this->storeAttachment($m, $file);
            }
            return $m;
        });
        $this->markRead($u, $msg->id, $msg->id);
        $this->alert($msg, $msg, $u);

        return response()->json(['message' => 'Sent.', 'data' => $this->summary($msg->fresh('sender'))], 201);
    }

    /** POST /registration/staff-messages/{id}/reply */
    public function reply(Request $request, int $id): JsonResponse
    {
        $u = $request->user();
        $root = $this->root($u, $id);
        $v = $request->validate(['body' => ['required', 'string', 'max:5000'], 'attachment' => ['nullable', 'file']]);
        $file = $this->checkedAttachment($request->file('attachment'));

        $msg = DB::transaction(function () use ($u, $root, $v, $file) {
            $m = StaffMessage::create([
                'channel' => self::CHANNEL, 'conversation_id' => $root->id, 'sender_id' => $u->id, 'body' => $this->plain($v['body'], 5000), 'kind' => 'message',
            ]);
            if ($file) {
                $this->storeAttachment($m, $file);
            }
            return $m;
        });
        $this->markRead($u, $root->id, $msg->id);
        $this->alert($root, $msg, $u);

        return response()->json(['message' => 'Reply sent.', 'data' => $this->message($msg->fresh('sender'), $root)], 201);
    }

    /** GET /registration/staff-messages/{id}/attachments/{message} — private download; same visibility as the conversation. */
    public function attachment(Request $request, int $id, int $message)
    {
        $root = $this->root($request->user(), $id);
        $m = StaffMessage::where('channel', self::CHANNEL)->where('conversation_id', $root->id)->whereKey($message)->whereNotNull('attachment_path')->first();
        abort_unless($m, 404, 'Attachment not found.');
        $path = (string) $m->attachment_path;
        if (! preg_match('#^staff-messages/\d+/\d{4}/\d{2}/[0-9a-f\-]{36}\.[a-z0-9]{1,5}$#', $path)) {
            abort(404, 'Attachment not found.');
        }
        $disk = Storage::disk((string) config('team_documents.disk'));
        abort_unless($disk->exists($path), 404, 'The file is no longer available.');

        return $disk->response($path, $m->attachment_name, [
            'Content-Type' => $m->attachment_mime, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'private, no-store',
        ], 'attachment');
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0:string,1:?int} */
    private function resolveRecipient(User $u, string $recipient): array
    {
        if (! $this->isManagement($u)) {
            // Registration Team always writes to Management; any client-supplied recipient is ignored.
            if (! User::where('role', 'admin')->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['recipient' => 'There is no active Management account to receive this message.']);
            }
            return ['management', null];
        }
        if ($recipient === '' || $recipient === 'registration_team') {
            if (! User::whereIn('role', self::TEAM_ROLES)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['recipient' => 'There is no active Registration Team member to receive this message.']);
            }
            return ['registration_team', null];
        }
        if (preg_match('/^member:(\d+)$/', $recipient, $m)) {
            $member = User::whereKey((int) $m[1])->whereIn('role', self::TEAM_ROLES)->where('status', 'active')->first();
            if ($member) {
                return ['member', $member->id];
            }
        }
        throw ValidationException::withMessages(['recipient' => 'Choose the whole Registration Team or one active officer.']);
    }

    /** @return array{0:?string,1:?int} */
    private function resolveContext(?string $type, ?int $id): array
    {
        if (! $type || ! $id) {
            return [null, null];
        }
        $exists = $type === 'form' ? RegistrationForm::whereKey($id)->exists() : RegistrationFormSubmission::whereKey($id)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['context_id' => 'The linked ' . ($type === 'form' ? 'form' : 'application') . ' does not exist.']);
        }
        return [$type, $id];
    }

    private function contextLabel(StaffMessage $root): ?array
    {
        if (! $root->context_type || ! $root->context_id) {
            return null;
        }
        if ($root->context_type === 'form') {
            $f = RegistrationForm::find($root->context_id);
            return $f ? ['type' => 'form', 'id' => $f->id, 'label' => 'Form: ' . $f->title, 'link' => '/registration/forms/' . $f->id] : null;
        }
        $s = RegistrationFormSubmission::find($root->context_id);
        return $s ? ['type' => 'application', 'id' => $s->id, 'label' => 'Application ' . $s->reference . ' — ' . $s->form_title, 'link' => '/registration/form-applications/' . $s->id] : null;
    }

    private function recipientLabel(StaffMessage $root): string
    {
        return match ($root->recipient_scope) {
            'management' => 'Management',
            'registration_team' => 'Whole Registration Team',
            'member' => (User::find($root->recipient_id)?->name ?? 'Registration Officer'),
            default => 'Registration Team',
        };
    }

    private function roleLabel(?string $role): string
    {
        return ['admin' => 'Management', 'registration_lead' => 'Registration Lead', 'registration_member' => 'Registration Officer'][$role] ?? 'Staff';
    }

    private function summary(StaffMessage $root): array
    {
        return [
            'id' => $root->id, 'subject' => $root->subject, 'kind' => $root->kind ?: 'message', 'kind_label' => self::KINDS[$root->kind ?: 'message'] ?? 'Message',
            'from' => ['id' => $root->sender_id, 'name' => $root->sender->name ?? 'Unknown', 'role' => $root->sender->role ?? null, 'role_label' => $this->roleLabel($root->sender->role ?? null)],
            'to' => ['scope' => $root->recipient_scope, 'id' => $root->recipient_id, 'label' => $this->recipientLabel($root)],
            'context' => $this->contextLabel($root),
            'created_at' => optional($root->created_at)->toIso8601String(),
        ];
    }

    private function message(StaffMessage $m, StaffMessage $root): array
    {
        $senderIsManagement = ($m->sender->role ?? null) === 'admin';
        return [
            'id' => $m->id, 'body' => $m->body,
            'sender' => ['id' => $m->sender_id, 'name' => $m->sender->name ?? 'Unknown', 'role' => $m->sender->role ?? null, 'role_label' => $this->roleLabel($m->sender->role ?? null)],
            // Who the message is FOR: Management's messages go to the conversation's team audience; team messages go to Management.
            'to_label' => $senderIsManagement
                ? ($root->recipient_scope === 'management' ? ($root->sender->name ?? 'Registration Officer') : $this->recipientLabel($root))
                : 'Management',
            'attachment' => $m->attachment_path ? ['name' => $m->attachment_name, 'size' => $m->attachment_size, 'mime' => $m->attachment_mime,
                'url' => '/registration/staff-messages/' . $root->id . '/attachments/' . $m->id] : null,
            'created_at' => optional($m->created_at)->toIso8601String(),
        ];
    }

    /** Unread = messages from someone else after the user's last read message, per conversation. @return array<int,int> */
    private function unreadByConversation(User $u, array $ids, array $reads): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        $rows = StaffMessage::where('channel', self::CHANNEL)->whereIn('conversation_id', $ids)->where('sender_id', '!=', $u->id)->get(['id', 'conversation_id']);
        foreach ($rows as $r) {
            if ($r->id > (int) ($reads[$r->conversation_id] ?? 0)) {
                $out[$r->conversation_id] = ($out[$r->conversation_id] ?? 0) + 1;
            }
        }
        return $out;
    }

    private function markRead(User $u, int $conversationId, int $messageId): void
    {
        $row = DB::table('staff_message_reads')->where('user_id', $u->id)->where('conversation_id', $conversationId)->first();
        if (! $row) {
            DB::table('staff_message_reads')->insert(['user_id' => $u->id, 'conversation_id' => $conversationId, 'last_read_message_id' => $messageId, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($messageId > (int) $row->last_read_message_id) {
            DB::table('staff_message_reads')->where('id', $row->id)->update(['last_read_message_id' => $messageId, 'updated_at' => now()]);
        }
    }

    /** In-app alert to the other side only (title + who sent it; never the message text). Failure never undoes the message. */
    private function alert(StaffMessage $root, StaffMessage $msg, User $sender): void
    {
        try {
            if ($this->isManagement($sender)) {
                $q = User::whereIn('role', self::TEAM_ROLES)->where('status', 'active');
                if ($root->recipient_scope === 'member') {
                    $q->whereKey($root->recipient_id);
                } elseif ($root->recipient_scope === 'management') {
                    $q->whereKey($root->sender_id);   // Management replying to a conversation an officer started
                }
                $recipients = $q->get();
                $link = '/registration/messages?c=' . $root->id;
            } else {
                $recipients = User::where('role', 'admin')->where('status', 'active')->get();
                $link = '/admin/registration-messages?c=' . $root->id;
            }
            $title = ($msg->id === $root->id ? 'New ' . strtolower(self::KINDS[$root->kind ?: 'message'] ?? 'message') : 'New reply') . ' from ' . $sender->name;
            $note = new RegistrationAlertNotification($title, 'Subject: ' . Str::limit((string) $root->subject, 80), 'staff_message', ['link' => $link, 'conversation_id' => $root->id]);
            $recipients->reject(fn (User $r) => $r->id === $sender->id)->each(fn (User $r) => $r->notify($note));
        } catch (\Throwable $e) {
            Log::warning('Registration staff message alert failed', ['conversation_id' => $root->id, 'error' => class_basename($e)]);
        }
    }

    private function plain(string $s, int $max): string
    {
        $s = trim(strip_tags(str_replace("\0", '', $s)));
        return mb_substr($s, 0, $max);
    }

    /** Validates BEFORE anything is saved. Documents use the existing team-documents rules; images: jpg/png/webp up to 5 MB. */
    private function checkedAttachment(?UploadedFile $file): ?array
    {
        if (! $file) {
            return null;
        }
        $svc = app(TeamAttachmentService::class);
        $info = $svc->prepare($file);   // throws a ValidationException('attachment') for unsupported / oversized files
        if ($info['kind'] === 'image') {
            $ext = strtolower((string) $file->guessExtension());
            if (! isset(self::IMAGE_TYPES[$ext])) {
                throw ValidationException::withMessages(['attachment' => 'Images must be JPG, PNG or WebP.']);
            }
            return ['file' => $file, 'ext' => $ext === 'jpeg' ? 'jpg' : $ext, 'mime' => self::IMAGE_TYPES[$ext]];
        }
        return ['file' => $file, 'ext' => $info['extension'], 'mime' => $info['mime']];
    }

    /** Private disk (config team_documents.disk), server-generated name. Inside the message's transaction: no message without its file. */
    private function storeAttachment(StaffMessage $m, array $a): void
    {
        $path = 'staff-messages/' . $m->conversation_id . '/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $a['ext'];
        $real = $a['file']->getRealPath();
        $stream = $real ? @fopen($real, 'rb') : false;
        if ($stream === false) {
            throw ValidationException::withMessages(['attachment' => 'The file could not be read. Please try again.']);
        }
        try {
            $ok = \App\Support\DiskWriter::put((string) config('team_documents.disk'), $path, $stream);
        } catch (\Throwable $e) {
            Log::warning('Staff message attachment storage failed', ['error' => class_basename($e)]);
            $ok = false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if (! $ok) {
            throw ValidationException::withMessages(['attachment' => 'The attachment could not be saved. Nothing was sent; please try again.']);
        }
        $name = preg_replace('/[^\w.\- ]+/u', '_', pathinfo((string) $a['file']->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'attachment';
        $m->forceFill(['attachment_path' => $path, 'attachment_name' => mb_substr($name, 0, 150) . '.' . $a['ext'], 'attachment_mime' => $a['mime'], 'attachment_size' => (int) $a['file']->getSize()])->save();
    }
}
