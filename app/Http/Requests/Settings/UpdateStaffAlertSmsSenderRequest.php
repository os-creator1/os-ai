<?php

namespace App\Http\Requests\Settings;

use App\Library\PlatformOwner\PlatformOwnerAuthority;
use Illuminate\Foundation\Http\FormRequest;

/** Platform Owner only: choosing the SMS number staff alerts are sent from. Authorised by the Platform Owner rule on the server. */
class UpdateStaffAlertSmsSenderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(PlatformOwnerAuthority::class)->allowsRequest($this);
    }

    public function rules(): array
    {
        return ['number_id' => ['required', 'regex:/^(managed|byo):[1-9]\d*$/']];
    }
}
