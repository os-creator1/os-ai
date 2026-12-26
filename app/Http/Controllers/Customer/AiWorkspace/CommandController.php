<?php

namespace App\Http\Controllers\Customer\AiWorkspace;

use App\Http\Controllers\Controller;
use App\Library\AiWorkspace\CommandRegistry;
use App\Library\AiWorkspace\WorkspaceMode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/** The command bar's list for this person, here. Read only; no model is called. */
class CommandController extends Controller
{
    public function index(CommandRegistry $registry): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless(WorkspaceMode::availableTo($user), 404);

        return response()->json($registry->for($user))->header('Cache-Control', 'no-store, private');
    }
}
