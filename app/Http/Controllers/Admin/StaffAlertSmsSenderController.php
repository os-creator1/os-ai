<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Settings\UpdateStaffAlertSmsSenderRequest;
use App\Library\Messaging\PlatformStaffAlertSender;
use Illuminate\Http\RedirectResponse;

/**
 * Platform Owner → Settings → System email tab → "Staff alert SMS number". Inside the EnsureUserIsAdministrator
 * group; the request and PlatformStaffAlertSender::select() each re-check the Platform Owner rule.
 */
class StaffAlertSmsSenderController extends AdminBaseController
{
    public function __construct(private readonly PlatformStaffAlertSender $sender)
    {
    }

    public function save(UpdateStaffAlertSmsSenderRequest $request): RedirectResponse
    {
        [$kind, $id] = explode(':', $request->validated()['number_id']);

        $this->sender->select((int) $request->user()->id, (int) $id, $kind);

        return redirect()->route('admin.settings.general', ['tab' => 'email'])->with([
            'status' => 'success',
            'message' => 'Staff alert SMS number saved. Every business now sends staff text alerts from it.',
        ]);
    }
}
