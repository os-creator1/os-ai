<?php

namespace App\Http\Controllers\Customer\AiWorkspace;

use App\Http\Controllers\Controller;
use App\Library\AiWorkspace\WorkspaceMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Saves the signed-in person's own Classic / AI choice: one column on the acting user and nothing else. */
class WorkspaceModeController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        abort_unless(WorkspaceMode::enabled(), 404);

        $validated = $request->validate(['mode' => ['required', 'string', Rule::in(WorkspaceMode::values())]]);

        $request->user()->forceFill(['workspace_mode' => $validated['mode']])->save();

        return redirect()->route('user.home');
    }
}
