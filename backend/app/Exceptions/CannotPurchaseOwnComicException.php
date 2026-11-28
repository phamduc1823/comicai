<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CannotPurchaseOwnComicException extends Exception
{
    protected $message = 'Bạn là tác giả của bộ truyện này và có quyền đọc miễn phí mà không cần mua.';

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'error_code' => 'CANNOT_PURCHASE_OWN_COMIC',
            'message' => $this->message,
        ], 422);
    }
}
