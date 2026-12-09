<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** An error whose message is safe to show to the administrator or visitor. */
class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage()], $this->status, ['Cache-Control' => 'no-store']);
    }
}
