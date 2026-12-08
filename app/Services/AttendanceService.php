<?php

namespace App\Services;

use App\Enums\AttendanceSource;
use App\Enums\SubscriptionStatus;
use App\Models\Attendance;
use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    public function __construct(
        private readonly QrCodeService $qrCodes,
        private readonly AuditService $audit,
    ) {}

    /**
     * Resolve a scanned/entered code to a member and check them in.
     *
     * Accepts the secret QR token (`member_qr_codes.token`) and, as a
     * fallback, the visible member_code (e.g. "M260043") printed on member
     * cards / shown in the app. Android clients scan the member_code, so
     * rejecting it as an "invalid QR code" broke attendance. member_code is
     * unique per business and the lookup stays tenant-scoped (plus an
     * explicit scanner-business check below); an authenticated owner can
     * already check a member in by member_id, so this adds no new privilege.
     */
    public function scan(string $token, ?User $scanner = null): Attendance
    {
        return $this->scanCode($token, $scanner, 'token');
    }

    public function scanByMemberCode(string $memberCode, ?User $scanner = null): Attendance
    {
        return $this->scanCode($memberCode, $scanner, 'member_code');
    }

    private function scanCode(string $code, ?User $scanner, string $errorField): Attendance
    {
        $code = trim($code);

        $member = $this->qrCodes->findActiveByToken($code)?->member()->first();

        // QR tokens are stored lower-cased; tolerate upper-case scans.
        if (! $member && Str::lower($code) !== $code) {
            $member = $this->qrCodes->findActiveByToken(Str::lower($code))?->member()->first();
        }

        $member ??= $this->findByMemberCode($code);

        // member_code is only unique within a business: never let a scanner
        // record attendance for a member of another business, even when the
        // tenant scope is bypassed (e.g. super-admin context).
        if ($member && $scanner?->business_id
            && (int) $member->business_id !== (int) $scanner->business_id) {
            $member = null;
        }

        if (! $member) {
            throw ValidationException::withMessages([
                $errorField => 'Invalid or inactive QR code.',
            ]);
        }

        return $this->checkIn($member, AttendanceSource::Qr, $scanner);
    }

    private function findByMemberCode(string $code): ?Member
    {
        return Member::query()->where('member_code', $code)->first()
            ?? Member::query()->where('member_code', Str::upper($code))->first();
    }

    public function checkIn(
        Member $member,
        AttendanceSource $source = AttendanceSource::Manual,
        ?User $scanner = null,
    ): Attendance {
        $subscription = $member->subscriptions()
            ->active()
            ->latest('id')
            ->first()
            ?? $member->subscriptions()
                ->where('status', '!=', SubscriptionStatus::Cancelled)
                ->latest('id')
                ->first();

        return DB::transaction(function () use ($member, $subscription, $source, $scanner) {
            $alreadyToday = Attendance::query()
                ->where('member_id', $member->id)
                ->whereDate('check_in_at', now())
                ->lockForUpdate()
                ->exists();

            if ($alreadyToday) {
                throw ValidationException::withMessages([
                    'attendance' => 'Attendance already recorded for today.',
                ]);
            }

            $attendance = Attendance::query()->create([
                'business_id' => $member->business_id,
                'member_id' => $member->id,
                'subscription_id' => $subscription?->id,
                'scanned_by' => $scanner?->id,
                'check_in_at' => now(),
                'source' => $source,
            ]);

            $this->audit->log('attendance.checked_in', $attendance);

            return $attendance->fresh(['member', 'subscription']);
        });
    }
}
