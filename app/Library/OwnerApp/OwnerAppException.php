<?php

namespace App\Library\OwnerApp;

use RuntimeException;

/** A refusal with a stable code and a message that is safe to show on the phone. */
class OwnerAppException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['error' => ['code' => $this->errorCode, 'message' => $this->getMessage()]], $this->status)
            ->header('Cache-Control', 'no-store');
    }

    /** An expected refusal, not an application error. */
    public function report(): bool
    {
        return true;
    }
}
