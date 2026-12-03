<?php

namespace App\Http\Controllers;

use App\Library\Newsletters\EmailSuppression;
use App\Models\Business;
use Illuminate\Http\Request;

/**
 * The public email unsubscribe page. GET only SHOWS a confirmation (so a mail scanner that
 * prefetches links cannot unsubscribe anyone); the POST — from the button or from a mail
 * client's RFC 8058 one-click request — records the suppression. The token is signed over
 * the Business and address, so nothing else can be suppressed through it.
 */
class EmailUnsubscribeController extends Controller
{
    public function show(string $token)
    {
        $parsed = EmailSuppression::parse($token);
        $business = $parsed === null ? null : Business::query()->find($parsed['business_id']);

        abort_if($business === null, 404);

        return view('public.email-unsubscribe', [
            'business' => $business->name,
            'done' => EmailSuppression::isSuppressed((int) $business->id, $parsed['email']),
            'email' => $this->mask($parsed['email']),
        ]);
    }

    public function store(Request $request, string $token)
    {
        $parsed = EmailSuppression::parse($token);
        $business = $parsed === null ? null : Business::query()->find($parsed['business_id']);

        abort_if($business === null, 404);

        EmailSuppression::suppress((int) $business->id, $parsed['email'], 'unsubscribed', 'link', $parsed['newsletter_id']);

        if ($request->wantsJson() || $request->has('List-Unsubscribe')) {
            return response('', 200);
        }

        return view('public.email-unsubscribe', ['business' => $business->name, 'done' => true, 'email' => $this->mask($parsed['email'])]);
    }

    private function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }
}
