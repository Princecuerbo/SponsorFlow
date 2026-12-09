<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ProgramStatus;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\SponsorshipProgram;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_application_populates_student_dashboard_cards(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $student->update(['privacy_consent_at' => now()]);
        $profile = StudentProfile::factory()->verified()->create([
            'user_id' => $student->id,
        ]);
        $program = SponsorshipProgram::factory()->create(['program_name' => 'DORSU Completion Grant']);
        Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Approved,
            'approved_at' => now(),
        ]);

        $this->actingAs($student)
            ->withSession(['data_privacy_consented' => true, 'privacy_consented_session' => true])
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('CURRENT ACTIVE SPONSORSHIP')
            ->assertSee('DORSU Completion Grant')
            ->assertSee('Grant Awarded')
            ->assertDontSee('Application Status Timeline');
    }

    public function test_student_without_applications_dashboard_renders_without_legacy_document_section(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $student->update(['privacy_consent_at' => now()]);
        StudentProfile::factory()->create([
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->withSession(['privacy_consented_session' => true])
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('My Applications')
            ->assertDontSee('Document Verification Check')
            ->assertDontSee('Not Uploaded')
            ->assertDontSee('[cite:');
    }

    public function test_expired_program_is_not_counted_as_an_active_sponsorship(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $student->update(['privacy_consent_at' => now()]);
        $profile = StudentProfile::factory()->verified()->create([
            'user_id' => $student->id,
        ]);
        $program = SponsorshipProgram::factory()->create(['status' => ProgramStatus::Expired]);
        Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Approved,
        ]);

        $this->actingAs($student)
            ->withSession(['data_privacy_consented' => true, 'privacy_consented_session' => true])
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('CURRENT ACTIVE SPONSORSHIP')
            ->assertSee('No Active Sponsorship')
            ->assertDontSee('DORSU Completion Grant');
    }

    public function test_multiple_qualifying_sponsorships_are_surfaced_without_deleting_records(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $student->update(['privacy_consent_at' => now()]);
        $profile = StudentProfile::factory()->verified()->create([
            'user_id' => $student->id,
        ]);
        $firstProgram = SponsorshipProgram::factory()->create(['program_name' => 'First Active Grant']);
        $secondProgram = SponsorshipProgram::factory()->create(['program_name' => 'Second Active Grant']);

        foreach ([
            [$firstProgram, now()->subDay()],
            [$secondProgram, now()],
        ] as [$program, $approvedAt]) {
            Application::factory()->create([
                'student_profile_id' => $profile->id,
                'sponsorship_program_id' => $program->id,
                'status' => ApplicationStatus::Approved,
                'approved_at' => $approvedAt,
            ]);
        }

        $this->actingAs($student)
            ->withSession(['data_privacy_consented' => true, 'privacy_consented_session' => true])
            ->get(route('student.dashboard'))
            ->assertOk()
            ->assertSee('Second Active Grant')
            ->assertSee('(+1 more)');

        $this->assertSame(2, Application::query()
            ->where('student_profile_id', $profile->id)
            ->where('status', ApplicationStatus::Approved)
            ->count());
    }
}
