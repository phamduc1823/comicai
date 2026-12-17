<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CreatorManagementException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ResubmitCreatorApplicationRequest;
use App\Http\Requests\SubmitCreatorApplicationRequest;
use App\Http\Resources\CreatorApplicationResource;
use App\Http\Resources\CreatorProfileResource;
use App\Models\CreatorApplication;
use App\Models\CreatorProfile;
use App\Services\CreatorManagementService;
use App\Services\PhoneVerificationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CreatorApplicationController extends Controller
{
    public function __construct(
        protected CreatorManagementService $service,
        protected PhoneVerificationService $phoneVerification
    ) {}

    /**
     * Get the authenticated user's current application and creator profile (if any).
     */
    public function myApplication(Request $request): JsonResponse
    {
        $user = $request->user();

        $application = CreatorApplication::query()
            ->where('user_id', $user->id)
            ->with([
                'histories' => fn ($q) => $q->orderBy('version', 'desc')->orderBy('id', 'desc'),
                'reviewer',
                'user',
            ])
            ->orderBy('id', 'desc')
            ->first();

        $profile = CreatorProfile::query()
            ->where('user_id', $user->id)
            ->with('user')
            ->first();

        return response()->json([
            'application' => $application ? new CreatorApplicationResource($application) : null,
            'profile' => $profile ? new CreatorProfileResource($profile) : null,
        ]);
    }

    /**
     * Gửi mã xác minh tới số điện thoại người nộp.
     */
    public function sendPhoneCode(Request $request): JsonResponse
    {
        $code = $this->phoneVerification->sendCode($request->user(), $this->validatedPhone($request));

        return response()->json([
            'message' => 'Đã tạo mã xác minh, có hiệu lực trong 5 phút.',
            // Chỉ có ở chế độ demo: hệ thống chưa gửi SMS thật.
            'demo_code' => $code,
        ]);
    }

    /**
     * Kiểm tra mã xác minh số điện thoại.
     */
    public function verifyPhoneCode(Request $request): JsonResponse
    {
        $phone = $this->validatedPhone($request);
        $validated = $request->validate(
            ['code' => ['required', 'digits:6']],
            ['code.*' => 'Mã xác minh gồm 6 chữ số.']
        );
        $this->phoneVerification->verifyCode($request->user(), $phone, $validated['code']);

        return response()->json(['message' => 'Đã xác minh số điện thoại.']);
    }

    private function validatedPhone(Request $request): string
    {
        $phone = PhoneVerificationService::normalize($request->string('phone')->value());
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Số điện thoại phải là số di động Việt Nam gồm 10 chữ số.']);
        }

        return $phone;
    }

    /**
     * Dữ liệu hồ sơ kèm số điện thoại đã xác minh, thời điểm và phiên bản cam kết.
     */
    private function withCommitment(FormRequest $request): array
    {
        $phone = (string) PhoneVerificationService::normalize($request->validated('phone'));
        $verifiedAt = $this->phoneVerification->verifiedAt($request->user(), $phone);
        if (! $verifiedAt) {
            throw new CreatorManagementException('Vui lòng xác minh số điện thoại trước khi gửi hồ sơ.', 422, 'PHONE_NOT_VERIFIED');
        }

        return [
            ...$request->validated(),
            'phone' => $phone,
            'phone_verified_at' => Carbon::parse($verifiedAt),
            'commitment_accepted_at' => now(),
            'commitment_version' => config('legal.creator_policy_version'),
        ];
    }

    /**
     * Submit a new creator application (first-time or re-application).
     */
    public function store(SubmitCreatorApplicationRequest $request): JsonResponse
    {
        $application = $this->service->submitApplication($request->user(), $this->withCommitment($request));
        $application->load(['histories', 'user']);

        return response()->json([
            'message' => 'Hồ sơ đăng ký Creator đã được gửi thành công. Vui lòng chờ Admin xét duyệt.',
            'data' => new CreatorApplicationResource($application),
        ], 201);
    }

    /**
     * Cancel an active pending application.
     */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $application = $this->service->cancelApplication($request->user(), $id);
        $application->load(['histories', 'user']);

        return response()->json([
            'message' => 'Đã hủy hồ sơ đăng ký Creator thành công.',
            'data' => new CreatorApplicationResource($application),
        ]);
    }

    /**
     * Resubmit a rejected application with corrections.
     */
    public function resubmit(ResubmitCreatorApplicationRequest $request, int $id): JsonResponse
    {
        $application = $this->service->resubmitApplication($request->user(), $id, $this->withCommitment($request));
        $application->load(['histories', 'user']);

        return response()->json([
            'message' => 'Đã gửi lại hồ sơ đăng ký Creator thành công. Vui lòng chờ Admin xét duyệt.',
            'data' => new CreatorApplicationResource($application),
        ]);
    }
}
