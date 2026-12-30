<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Pelanggaran aturan bisnis yang aman ditampilkan ke pengguna. */
class BusinessRuleException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return false;
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $this->getMessage(),
            'code' => 'business_rule',
            'details' => $this->details,
        ]), $this->status);
    }
}
