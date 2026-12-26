<?php

namespace App\Library\PlatformOwner;

/**
 * The only reasons a send is allowed past an account's service switch. Each names a message the PLATFORM sends to one
 * of its own users, never a message an account sends to its contacts. It is set on the sending object by the code that
 * composes the message, never read from request data, so no caller can claim it.
 */
enum PlatformSendPurpose: string
{
    case SignInCode = 'sign_in_code';
    case BillingNotice = 'billing_notice';
    case PlatformNotice = 'platform_notice';
}
