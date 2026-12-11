<?php

namespace App\Http\Controllers\Customer\Business;

use App\Http\Controllers\Customer\Business\Concerns\ResolvesBusinessTenancy;
use App\Http\Controllers\Customer\CustomerBaseController;
use App\Library\Contacts\ContactDirectory;
use App\Library\Snippets\MessageSnippetManager;
use App\Library\Snippets\SnippetCatalog;
use App\Library\Snippets\SnippetContext;
use App\Library\Snippets\SnippetPreviewService;
use App\Library\Snippets\SnippetRenderer;
use App\Models\Business;
use App\Models\MessageSnippet;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Settings → Email & SMS snippets: the list, the editor and the editor's live
 * preview. Every rule (shortcut, channels, tokens) lives in MessageSnippetManager
 * and every value in SnippetRenderer; this controller resolves tenancy,
 * authorizes, and shapes the answer.
 *
 * Permission: `chat_box` — whoever may use Conversations may use and maintain the
 * Business's snippets (no new permission string). A snippet uid of another
 * Business is a 404, and the preview only ever reads a contact the actor may
 * reach in THIS Business.
 *
 * (This application's handler answers a failed JSON request with HTTP 200, so
 * validation failures are returned explicitly as 422 here.)
 */
class MessageSnippetsController extends CustomerBaseController
{
    use ResolvesBusinessTenancy;

    private const PERMISSION = 'chat_box';

    public function __construct(
        private readonly MessageSnippetManager $snippets,
        private readonly SnippetPreviewService $preview,
        private readonly SnippetRenderer $renderer,
    ) {
    }

    public function listing(string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        $snippets = $this->snippets->list($business);
        $usage = $this->snippets->usageCounts($business, $snippets);

        $rows = $snippets->map(function (MessageSnippet $s) use ($usage, $business): array {
            $preview = $s->sms_enabled && trim((string) $s->sms_body) !== '' ? (string) $s->sms_body : ($s->email_enabled ? (string) $s->email_body : '');
            $subject = ! ($s->sms_enabled && trim((string) $s->sms_body) !== '') && $s->email_enabled && trim((string) $s->email_subject) !== '' ? 'Subject: ' . $s->email_subject . ' — ' : '';

            return [
                'uid' => $s->uid,
                'name' => $s->name,
                'shortcut' => $s->shortcut,
                'sms' => $s->sms_enabled,
                'email' => $s->email_enabled,
                'draft' => ($s->sms_enabled && ! $s->isReadyFor('sms')) || ($s->email_enabled && ! $s->isReadyFor('email')),
                'used' => $usage[$s->uid] ?? 0,
                'preview' => $subject . $preview,
            ];
        })->all();

        return view('customer.settings.snippets.index', [
            'workspace' => $workspace,
            'business' => $business,
            'rows' => $rows,
            'groups' => SnippetCatalog::groups(),
            'canManage' => true,
        ]);
    }

    public function create(string $workspaceUid, string $businessUid): View
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        return $this->editor($workspace, $business, null);
    }

    public function edit(string $workspaceUid, string $businessUid, string $snippetUid): View
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        return $this->editor($workspace, $business, $this->snippet($business, $snippetUid));
    }

    public function store(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        try {
            $snippet = $this->snippets->create($business, $this->input($request), (int) Auth::id());
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }

        return $this->saved($workspace->uid, $business->uid, $snippet);
    }

    public function update(string $workspaceUid, string $businessUid, string $snippetUid, Request $request): JsonResponse
    {
        [$workspace, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);
        $snippet = $this->snippet($business, $snippetUid);

        try {
            $snippet = $this->snippets->update($business, $snippet, $this->input($request));
        } catch (ValidationException $exception) {
            return $this->invalid($exception);
        }

        return $this->saved($workspace->uid, $business->uid, $snippet);
    }

    public function duplicate(string $workspaceUid, string $businessUid, string $snippetUid): RedirectResponse
    {
        [, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        $copy = $this->snippets->duplicate($business, $this->snippet($business, $snippetUid), (int) Auth::id());

        return redirect()->route('customer.workspaces.businesses.snippets.edit', [$workspaceUid, $businessUid, $copy->uid])
            ->with('flash_success', 'Duplicated. Give the copy its own name and shortcut.');
    }

    public function destroy(string $workspaceUid, string $businessUid, string $snippetUid): RedirectResponse
    {
        [, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        $snippet = $this->snippet($business, $snippetUid);
        $used = $this->snippets->usageCounts($business, collect([$snippet]))[$snippet->uid] ?? 0;
        $this->snippets->delete($business, $snippet);

        return redirect()->route('customer.workspaces.businesses.snippets.index', [$workspaceUid, $businessUid])
            ->with('flash_success', $used > 0
                ? sprintf('Deleted. %d automation%s that used it will be flagged until you pick another snippet (steps with a saved copy keep working).', $used, $used === 1 ? '' : 's')
                : 'Snippet deleted.');
    }

    /** Contacts the actor may preview with (this Business, reachable Locations). */
    public function contacts(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        [, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        $q = trim(mb_substr((string) $request->query('q', ''), 0, 80));
        $found = app(ContactDirectory::class)->search($business, $q, 8, (int) Auth::id());

        return response()->json(['contacts' => array_map(fn (array $c): array => ['uid' => $c['uid'], 'name' => $c['name'] ?: $c['phone']], $found)]);
    }

    /** Live preview of the editor's (unsaved) text for one authorized contact. */
    public function preview(string $workspaceUid, string $businessUid, Request $request): JsonResponse
    {
        [, $business] = $this->resolveBusinessTenancy($workspaceUid, $businessUid);
        $this->authorize(self::PERMISSION);

        $contact = $this->preview->authorizedContact($business, (string) $request->input('contact_uid', ''), (int) Auth::id());
        $context = SnippetContext::forConversation($business, $contact, (string) $request->input('booking_uid', ''));
        $fallback = trim((string) $request->input('first_name_fallback', '')) ?: null;

        $out = ['status' => 'success', 'contact' => $contact === null ? null : ['uid' => $contact->uid]];

        foreach (['sms_body' => 'sms', 'email_subject' => 'subject', 'email_body' => 'email'] as $field => $key) {
            $text = mb_substr((string) $request->input($field, ''), 0, 20000);
            $out[$key] = $this->preview->describe($this->renderer->render($text, $context, $fallback), $context);
        }

        return response()->json($out);
    }

    private function editor($workspace, Business $business, ?MessageSnippet $snippet): View
    {
        return view('customer.settings.snippets.edit', [
            'workspace' => $workspace,
            'business' => $business,
            'snippet' => $snippet,
            'groups' => SnippetCatalog::groups(),
        ]);
    }

    private function snippet(Business $business, string $uid): MessageSnippet
    {
        return $this->snippets->find($business, $uid) ?? abort(404);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->only(['name', 'shortcut', 'sms_enabled', 'email_enabled', 'sms_body', 'email_subject', 'email_body', 'first_name_fallback']);
    }

    private function saved(string $workspaceUid, string $businessUid, MessageSnippet $snippet): JsonResponse
    {
        $draft = ($snippet->sms_enabled && ! $snippet->isReadyFor('sms')) || ($snippet->email_enabled && ! $snippet->isReadyFor('email'));

        session()->flash('flash_success', $draft ? 'Saved as a draft. Finish the empty channel before using it.' : 'Snippet saved.');

        return response()->json([
            'status' => 'success',
            'redirect' => route('customer.workspaces.businesses.snippets.index', [$workspaceUid, $businessUid]),
            'uid' => $snippet->uid,
            'draft' => $draft,
        ]);
    }

    private function invalid(ValidationException $exception): JsonResponse
    {
        return response()->json(['status' => 'error', 'errors' => $exception->errors(), 'message' => collect($exception->errors())->flatten()->first()], 422);
    }
}
