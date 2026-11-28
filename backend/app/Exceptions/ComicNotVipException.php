<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ComicNotVipException extends Exception
{
    public function __construct(string $message = 'Truyện này không phải là truyện VIP và không yêu cầu mở khóa bằng Coin.')
    {
        parent::__construct($message, 422);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'error_code' => 'COMIC_NOT_VIP',
            'message' => $this->getMessage(),
        ], 422);
    }
}
