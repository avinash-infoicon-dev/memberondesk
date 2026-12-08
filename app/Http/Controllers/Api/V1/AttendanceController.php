<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AttendanceResource;
use App\Http\Responses\ApiResponse;
use App\Models\Attendance;
use App\Models\Member;
use App\Services\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceService $attendance) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Attendance::class);

        $records = Attendance::query()
            ->with('member')
            ->when($request->date('date'), fn ($q, $date) => $q->whereDate('check_in_at', $date))
            ->latest('check_in_at')
            ->paginate(30);

        return ApiResponse::success(AttendanceResource::collection($records), 'Data fetched successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Attendance::class);

        $data = $request->validate([
            'token' => ['required_without_all:member_id,member_code', 'string'],
            'member_code' => ['required_without_all:token,member_id', 'string'],
            'member_id' => ['required_without_all:token,member_code', 'integer', 'exists:members,id'],
        ]);

        // `token` is the QR token (member_qr_codes.token); clients may also
        // send the visible member_code (e.g. "M260043") as `token` or as the
        // explicit `member_code` field — scan() accepts both.
        $attendance = isset($data['token'])
            ? $this->attendance->scan($data['token'], $request->user())
            : (isset($data['member_code'])
                ? $this->attendance->scanByMemberCode($data['member_code'], $request->user())
                : $this->attendance->checkIn(
                    Member::query()->findOrFail($data['member_id']),
                    scanner: $request->user()
                ));

        $attendance->load(['member.activeSubscription', 'subscription']);

        $hasActiveMembership = (bool) $attendance->member?->activeSubscription;

        return ApiResponse::success(
            new AttendanceResource($attendance),
            $hasActiveMembership
                ? 'Attendance recorded successfully'
                : 'Attendance recorded. No active membership found.',
            201
        );
    }
}
