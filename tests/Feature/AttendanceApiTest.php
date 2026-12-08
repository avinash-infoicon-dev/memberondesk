<?php

namespace Tests\Feature;

use App\Enums\BusinessStatus;
use App\Enums\BusinessType;
use App\Enums\MemberStatus;
use App\Enums\UserRole;
use App\Models\Business;
use App\Models\Member;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_accepts_member_code_sent_as_token(): void
    {
        $owner = $this->gymOwner();
        $member = $this->memberWithCode($owner, 'M260043');

        Sanctum::actingAs($owner);

        // Exact payload reported as 422 "Invalid or inactive QR code."
        $this->postJson('/api/v1/attendance', ['token' => 'M260043'])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.member.id', $member->id)
            ->assertJsonPath('data.member.member_code', 'M260043');

        $this->assertDatabaseHas('attendance', ['member_id' => $member->id]);
    }

    public function test_attendance_accepts_explicit_member_code_field(): void
    {
        $owner = $this->gymOwner();
        $member = $this->memberWithCode($owner, 'M260043');

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/attendance', ['member_code' => 'M260043'])
            ->assertCreated()
            ->assertJsonPath('data.member.id', $member->id);
    }

    public function test_attendance_rejects_member_code_from_another_business(): void
    {
        $owner = $this->gymOwner();
        $otherOwner = $this->gymOwner();
        $this->memberWithCode($otherOwner, 'M260043');

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/attendance', ['token' => 'M260043'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Invalid or inactive QR code.');
    }

    private function memberWithCode(User $owner, string $code): Member
    {
        app(TenantContext::class)->bypass();

        return Member::query()->create([
            'business_id' => $owner->business_id,
            'member_code' => $code,
            'name' => 'Member '.$code,
            'phone' => '9888888888',
            'status' => MemberStatus::Active,
            'joined_at' => now(),
        ]);
    }

    private function gymOwner(): User
    {
        app(TenantContext::class)->bypass();
        $owner = User::factory()->create(['role' => UserRole::BusinessOwner]);
        $business = Business::query()->create([
            'name' => 'Attendance Gym',
            'type' => BusinessType::Gym,
            'owner_id' => $owner->id,
            'status' => BusinessStatus::Active,
            'activated_at' => now(),
        ]);
        $owner->update(['business_id' => $business->id]);
        app(TenantContext::class)->reset();

        return $owner->fresh();
    }
}
