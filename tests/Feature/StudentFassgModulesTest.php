<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\DocumentType;
use App\Enums\FixedListItemStatus;
use App\Enums\FixedListStatus;
use App\Enums\GeneratedBatchStatus;
use App\Enums\ProgramCategory;
use App\Enums\ProgramStatus;
use App\Enums\UserRole;
use App\Models\AcademicProgram;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\BatchCandidate;
use App\Models\FixedList;
use App\Models\FixedListItem;
use App\Models\GeneratedBatch;
use App\Models\Sponsor;
use App\Models\SponsorshipProgram;
use App\Models\SleFheRejection;
use App\Models\SleFheRequest;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudentFassgModulesTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsStudent(User $user)
    {
        return $this->actingAs($user)->withSession([
            'data_privacy_consented' => true,
            'privacy_consented_session' => true,
        ]);
    }

    public function test_fassg_program_form_lists_sponsor_users_without_existing_profiles(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $sponsorUser = User::factory()->create([
            'name' => 'Legacy Sponsor',
            'role' => UserRole::Sponsor,
        ]);

        $this->actingAs($fassg)
            ->get(route('fassg.programs.create'))
            ->assertOk()
            ->assertSee('Legacy Sponsor');

        $this->assertDatabaseHas('sponsors', ['user_id' => $sponsorUser->id]);
    }

    public function test_student_can_save_id_and_sync_sle_fhe_from_fixed_list(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $program = AcademicProgram::factory()->create();

        $this->actingAsStudent($student)->put(route('student.verification.update'), [
            'student_id_number' => '2024-00099',
            'academic_program_id' => $program->program_id,
            'course' => 'Bachelor of Science in Information Technology',
            'year_level' => 3,
            'birthdate' => '2004-06-15',
            'address' => 'Purok 2, Barangay San Isidro, Mati City, Davao Oriental',
            'barangay' => 'San Isidro',
            'is_rural' => '1',
        ])->assertRedirect(route('student.sle-fhe'));

        $this->assertDatabaseHas('student_profiles', [
            'user_id' => $student->id,
            'student_id_number' => '2024-00099',
        ]);
    }

    public function test_unverified_student_is_redirected_to_verification_before_accessing_sponsorships(): void
    {
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create();

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertRedirect(route('student.sle-fhe'))
            ->assertSessionHas('warning');

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertRedirect(route('student.sle-fhe'))
            ->assertSessionHas('warning');

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), [])
            ->assertRedirect(route('student.sle-fhe'))
            ->assertSessionHas('warning');

        $this->actingAsStudent($profile->user)
            ->getJson(route('api.programs.check-eligibility', $program))
            ->assertForbidden()
            ->assertJsonPath('status', 'verification_required')
            ->assertJsonPath('sle_fhe_status', 'Unverified');

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_pending_and_rejected_students_cannot_access_sponsorship_routes_or_eligibility_api(): void
    {
        $program = SponsorshipProgram::factory()->create();

        foreach (['Pending Review', 'Rejected'] as $status) {
            $profile = StudentProfile::factory()->create();
            if ($status === 'Pending Review') {
                SleFheRequest::create([
                    'student_profile_id' => $profile->id,
                    'province' => 'Davao Oriental',
                    'municipality_city' => 'Mati City',
                    'barangay' => 'Central',
                    'street_purok' => 'Purok 1',
                    'status' => 'pending',
                    'submitted_at' => now(),
                ]);
            } else {
                SleFheRejection::create(['student_profile_id' => $profile->id]);
            }

            $this->actingAsStudent($profile->user)
                ->get(route('student.programs.index'))
                ->assertRedirect(route('student.sle-fhe'))
                ->assertSessionHas('warning');

            $this->actingAsStudent($profile->user)
                ->get(route('student.apply', $program))
                ->assertRedirect(route('student.sle-fhe'));

            $this->actingAsStudent($profile->user)
                ->getJson(route('api.programs.check-eligibility', $program))
                ->assertForbidden()
                ->assertJsonPath('status', 'verification_required')
                ->assertJsonPath('sle_fhe_status', $status);

            $this->actingAsStudent($profile->user)
                ->post(route('student.applications.store'), [])
                ->assertRedirect(route('student.sle-fhe'))
                ->assertSessionHas('warning');
        }

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_dashboard_and_applications_empty_states_follow_sle_fhe_status(): void
    {
        $profiles = [
            'Unverified' => StudentProfile::factory()->create(),
            'Pending Review' => StudentProfile::factory()->create(),
            'Rejected' => StudentProfile::factory()->create(),
            'Verified' => StudentProfile::factory()->verified()->create(),
        ];

        SleFheRequest::create([
            'student_profile_id' => $profiles['Pending Review']->id,
            'province' => 'Davao Oriental',
            'municipality_city' => 'Mati City',
            'barangay' => 'Central',
            'street_purok' => 'Purok 1',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        SleFheRejection::create(['student_profile_id' => $profiles['Rejected']->id]);

        $expectedActions = [
            'Unverified' => 'Complete Verification',
            'Pending Review' => 'View Verification Status',
            'Rejected' => 'Complete Verification',
            'Verified' => 'Browse Sponsorship Opportunities',
        ];

        foreach ($profiles as $status => $profile) {
            $dashboard = $this->actingAsStudent($profile->user)->get(route('student.dashboard'));
            $dashboard->assertOk()->assertSee('No applications submitted yet')->assertSee($expectedActions[$status]);

            $applications = $this->actingAsStudent($profile->user)->get(route('student.applications.index'));
            $applications->assertOk()->assertSee('No applications yet')->assertSee($expectedActions[$status]);

            if ($status !== 'Verified') {
                $dashboard->assertDontSee('Browse Sponsorship Opportunities');
                $applications->assertDontSee('Browse Sponsorship Opportunities');
            }
        }
    }

    public function test_unverified_student_retains_application_history_details_profile_and_notifications(): void
    {
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create();
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.index'))
            ->assertOk()
            ->assertSee($program->program_name);
        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.show', $application))
            ->assertOk()
            ->assertSee($program->program_name);
        $this->actingAsStudent($profile->user)->get(route('student.profile'))->assertOk();
        $this->actingAsStudent($profile->user)->get(route('notifications.index'))->assertOk();
    }

    #[DataProvider('studentProgramIneligibilityCases')]
    public function test_program_cards_explain_verified_profile_mismatches(
        array $profileOverrides,
        array $programRequirements,
        string $reason,
    ): void {
        $profile = StudentProfile::factory()->verified()->create($profileOverrides);
        $program = SponsorshipProgram::factory()->create($programRequirements);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee($program->program_name)
            ->assertSee('Not Eligible')
            ->assertSee($reason)
            ->assertDontSee('Apply Now');
    }

    public static function studentProgramIneligibilityCases(): array
    {
        return [
            'year level mismatch' => [[], ['eligible_year_levels' => ['4']], 'Your year level does not qualify.'],
            'academic program mismatch' => [[], ['target_course' => 'BSHM'], 'Your course is not eligible for this program.'],
            'campus mismatch' => [['campus' => 'Main Campus'], ['eligible_campuses' => ['Baganga Campus']], 'Your registered campus (Main Campus) is not eligible'],
        ];
    }

    public function test_eligible_student_sees_apply_now_and_can_open_the_full_page_form(): void
    {
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'min_gpa' => null,
            'required_documents' => [],
            'target_course' => null,
            'address_requirement' => null,
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee($program->program_name)
            ->assertSee('Eligible')
            ->assertSee('Apply Now');

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertOk()
            ->assertViewIs('student.applications.create');
    }

    public function test_missing_verified_profile_fields_are_evidence_required_not_ineligible(): void
    {
        $profile = StudentProfile::factory()->verified()->create([
            'academic_program_id' => null,
            'course' => null,
            'campus' => null,
        ]);
        $program = SponsorshipProgram::factory()->create([
            'target_course' => 'BSIT',
            'eligible_year_levels' => ['3'],
            'eligible_campuses' => ['Main Campus'],
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee($program->program_name)
            ->assertSee('Additional Profile Information Required')
            ->assertSee('Review Profile Details')
            ->assertDontSee('Not Eligible');

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertRedirect(route('student.sle-fhe'));
    }

    public function test_missing_gpa_and_required_documents_are_requested_in_application_not_marked_ineligible(): void
    {
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'min_gpa' => 2.50,
            'required_documents' => ['Report Card / Certificate of Grades'],
            'address_requirement' => 'Rural residency in Davao Oriental',
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee('Eligible to Apply')
            ->assertSee('Application requirements')
            ->assertSee('Enter your current GPA in the application form')
            ->assertSee('Report Card / Certificate of Grades')
            ->assertSee('Apply Now')
            ->assertDontSee('Additional Evidence Required')
            ->assertDontSee('Continue Application')
            ->assertDontSee('Not Eligible');

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertOk()
            ->assertViewIs('student.applications.create')
            ->assertSee('Residential Area Type')
            ->assertSee('Select rural or urban');
    }

    public function test_rurality_required_by_a_program_cannot_be_silently_defaulted(): void
    {
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'target_course' => $profile->course,
            'address_requirement' => 'Rural residency in Davao Oriental',
        ]);
        $payload = $this->applicationPayload($program->id);
        unset($payload['is_rural_submitted']);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $payload)
            ->assertSessionHasErrors('is_rural_submitted');

        $this->assertSame(0, $profile->applications()->count());
    }

    public function test_closed_program_is_visible_with_availability_separate_from_eligibility(): void
    {
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create(['status' => ProgramStatus::Closed]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee($program->program_name)
            ->assertSee('Closed')
            ->assertSee('Applications Closed')
            ->assertDontSee('Apply Now');
    }

    public function test_student_course_matches_one_of_multiple_target_courses(): void
    {
        Storage::fake('public');

        $academicProgram = AcademicProgram::factory()->create(['name' => 'BSHM']);

        $profile = StudentProfile::factory()->verified()->create([
            'academic_program_id' => $academicProgram->program_id,
            'course' => 'BSHM',
        ]);
        $program = SponsorshipProgram::factory()->create([
            'target_course' => 'BSIT, BSHM',
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertOk();

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertRedirect(route('student.applications.index'));

        $this->assertDatabaseHas('applications', [
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
        ]);
    }

    #[DataProvider('applicationDetailReadOnlyCases')]
    public function test_application_detail_preserves_records_even_with_an_approved_batch(
        ApplicationStatus $status,
        ?string $activeReference,
    ): void {
        $profile = StudentProfile::factory()->verified()->create([
            'active_sponsorship_id' => null,
        ]);
        $program = SponsorshipProgram::factory()->create();
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => $status,
            'approved_at' => $status->isActiveSponsorship() || $status === ApplicationStatus::Expired
                ? now()->subDay() : null,
        ]);
        $active = match ($activeReference) {
            'current' => $application,
            'other' => Application::factory()->create([
                'student_profile_id' => $profile->id,
                'status' => ApplicationStatus::Ongoing,
                'approved_at' => now()->subDays(2),
            ]),
            default => null,
        };
        $profile->update(['active_sponsorship_id' => $active?->id]);
        $document = $application->documents()->create([
            'document_type' => DocumentType::CertificateOfGrades,
            'file_path' => 'applications/cap003-grades.pdf',
            'file_name' => 'cap003-grades.pdf',
        ]);
        $list = GeneratedBatch::factory()->create([
            'sponsorship_program_id' => $program->id,
            'status' => GeneratedBatchStatus::Approved,
        ]);
        BatchCandidate::factory()->create([
            'generated_batch_id' => $list->id,
            'application_id' => $application->id,
        ]);

        $applicationBefore = $application->fresh()->getRawOriginal();
        $profileBefore = $profile->fresh()->getRawOriginal();
        $activeBefore = $active?->fresh()->getRawOriginal();
        $documentBefore = $document->fresh()->getRawOriginal();
        $this->travel(1)->minutes();

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.show', $application))
            ->assertOk()
            ->assertViewIs('student.applications.show')
            ->assertViewHas('application', fn(Application $shown) => $shown->id === $application->id
                && $shown->status === $status
                && $shown->relationLoaded('documents')
                && $shown->sponsorshipProgram->relationLoaded('sponsor'))
            ->assertSee($status->value)
            ->assertSee($program->program_name)
            ->assertSee('cap003-grades.pdf');

        // Compare stored attributes so accessors cannot mask status or timestamp changes.
        $this->assertSame($applicationBefore, $application->fresh()->getRawOriginal());
        $this->assertSame($profileBefore, $profile->fresh()->getRawOriginal());
        $this->assertSame($activeBefore, $active?->fresh()->getRawOriginal());
        $this->assertSame($documentBefore, $document->fresh()->getRawOriginal());
    }

    public static function applicationDetailReadOnlyCases(): array
    {
        return [
            'pending without active reference' => [ApplicationStatus::Pending, null],
            'verified without active reference' => [ApplicationStatus::Verified, null],
            'pending with another active sponsorship' => [ApplicationStatus::Pending, 'other'],
            'verified with another active sponsorship' => [ApplicationStatus::Verified, 'other'],
            'rejected remains rejected' => [ApplicationStatus::Rejected, 'other'],
            'resubmission remains requested' => [ApplicationStatus::ResubmissionRequested, 'other'],
            'expired retains historical approval' => [ApplicationStatus::Expired, 'other'],
            'approved remains approved' => [ApplicationStatus::Approved, 'current'],
            'ongoing remains ongoing' => [ApplicationStatus::Ongoing, 'current'],
            'approved does not repair missing reference' => [ApplicationStatus::Approved, null],
        ];
    }

    public function test_application_detail_requires_authentication_and_student_ownership(): void
    {
        $owner = StudentProfile::factory()->verified()->create();
        $otherStudent = StudentProfile::factory()->verified()->create();
        $application = Application::factory()->create(['student_profile_id' => $owner->id]);
        $applicationBefore = $application->fresh()->getRawOriginal();
        $ownerBefore = $owner->fresh()->getRawOriginal();
        $otherStudentBefore = $otherStudent->fresh()->getRawOriginal();

        $this->get(route('student.applications.show', $application))
            ->assertRedirect(route('login'));

        $this->actingAsStudent($otherStudent->user)
            ->get(route('student.applications.show', $application))
            ->assertForbidden();

        $this->assertSame($applicationBefore, $application->fresh()->getRawOriginal());
        $this->assertSame($ownerBefore, $owner->fresh()->getRawOriginal());
        $this->assertSame($otherStudentBefore, $otherStudent->fresh()->getRawOriginal());
    }

    #[DataProvider('activeSponsorshipReadOnlyCases')]
    public function test_active_sponsorship_inspection_preserves_records_and_checks_ownership_status_and_expiration(
        ApplicationStatus $status,
        ProgramStatus $programStatus,
        ?int $endDateOffset,
        bool $belongsToStudent,
        bool $expected,
    ): void {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create([
            'status' => $programStatus,
            'end_date' => $endDateOffset === null ? null : now()->addDays($endDateOffset)->toDateString(),
        ]);
        $application = Application::factory()->create([
            'student_profile_id' => $belongsToStudent ? $profile->id : StudentProfile::factory()->create()->id,
            'sponsorship_program_id' => $program->id,
            'status' => $status,
        ]);

        foreach ([null, $application->id] as $reference) {
            $profile->update(['active_sponsorship_id' => $reference]);
            $profileBefore = $profile->fresh()->getRawOriginal();
            $applicationBefore = $application->fresh()->getRawOriginal();
            $inspected = $profile->fresh();

            $this->assertSame($expected, $inspected->hasActiveSponsorship());
            $this->assertSame($profileBefore, $inspected->getAttributes());
            $this->assertSame($profileBefore, $profile->fresh()->getRawOriginal());
            $this->assertSame($applicationBefore, $application->fresh()->getRawOriginal());
        }
    }

    public static function activeSponsorshipReadOnlyCases(): array
    {
        return [
            'approved without end date' => [ApplicationStatus::Approved, ProgramStatus::Open, null, true, true],
            'ongoing without end date' => [ApplicationStatus::Ongoing, ProgramStatus::Open, null, true, true],
            'future end date' => [ApplicationStatus::Approved, ProgramStatus::Open, 1, true, true],
            'end date is today' => [ApplicationStatus::Ongoing, ProgramStatus::Open, 0, true, true],
            'closed program remains active' => [ApplicationStatus::Approved, ProgramStatus::Closed, 1, true, true],
            'past end date' => [ApplicationStatus::Ongoing, ProgramStatus::Open, -1, true, false],
            'explicitly expired program' => [ApplicationStatus::Approved, ProgramStatus::Expired, 1, true, false],
            'pending is not active' => [ApplicationStatus::Pending, ProgramStatus::Open, null, true, false],
            'verified is not active' => [ApplicationStatus::Verified, ProgramStatus::Open, null, true, false],
            'rejected is not active' => [ApplicationStatus::Rejected, ProgramStatus::Open, null, true, false],
            'expired application is not active' => [ApplicationStatus::Expired, ProgramStatus::Open, null, true, false],
            'resubmission is not active' => [ApplicationStatus::ResubmissionRequested, ProgramStatus::Open, null, true, false],
            'another students approved application' => [ApplicationStatus::Approved, ProgramStatus::Open, null, false, false],
            'another students ongoing application' => [ApplicationStatus::Ongoing, ProgramStatus::Open, null, false, false],
        ];
    }

    public function test_active_sponsorship_inspection_finds_owned_application_without_repairing_foreign_reference(): void
    {
        $foreignApplication = Application::factory()->create(['status' => ApplicationStatus::Approved]);
        $profile = StudentProfile::factory()->create(['active_sponsorship_id' => $foreignApplication->id]);
        Application::factory()->create([
            'student_profile_id' => $profile->id,
            'status' => ApplicationStatus::Ongoing,
        ]);
        $profileBefore = $profile->fresh()->getRawOriginal();

        $this->assertTrue($profile->fresh()->hasActiveSponsorship());
        $this->assertSame($profileBefore, $profile->fresh()->getRawOriginal());
    }

    public function test_active_sponsorship_inspection_does_not_clear_a_soft_deleted_application_reference(): void
    {
        $profile = StudentProfile::factory()->create();
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'status' => ApplicationStatus::Approved,
        ]);
        $profile->update(['active_sponsorship_id' => $application->id]);
        $application->delete();
        $profileBefore = $profile->fresh()->getRawOriginal();

        $this->assertFalse($profile->fresh()->hasActiveSponsorship());
        $this->assertSame($profileBefore, $profile->fresh()->getRawOriginal());
    }

    public function test_pending_application_does_not_block_a_different_program(): void
    {
        Storage::fake('public');

        $profile = StudentProfile::factory()->verified()->create();
        $existingProgram = SponsorshipProgram::factory()->create();
        $newProgram = SponsorshipProgram::factory()->create([
            'target_course' => $profile->course,
            'address_requirement' => 'Rural barangay in Davao Oriental',
        ]);
        $existingApplication = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $existingProgram->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($newProgram->id))
            ->assertRedirect(route('student.applications.index'));

        $this->assertDatabaseHas('applications', [
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $newProgram->id,
        ]);

        $existingApplication->update(['status' => ApplicationStatus::Expired]);
    }

    public function test_student_cannot_submit_a_second_application_for_the_same_program(): void
    {
        Storage::fake('public');

        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create();
        Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertSessionHasErrors('application');

        $this->assertSame(1, Application::query()->where('student_profile_id', $profile->id)->count());
    }

    public function test_same_program_application_shows_view_link_and_blocks_the_create_page(): void
    {
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create();
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAsStudent($profile->user)
            ->get(route('student.programs.index'))
            ->assertOk()
            ->assertSee('View Application')
            ->assertSee(route('student.applications.show', $application), false)
            ->assertDontSee('Apply Now');

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.create', $program))
            ->assertRedirect(route('student.applications.show', $application));
    }

    public function test_expired_application_does_not_block_reapplication_to_same_program(): void
    {
        Storage::fake('local');

        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'target_course' => $profile->course,
            'address_requirement' => 'Rural barangay in Davao Oriental',
        ]);
        Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Expired,
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertRedirect(route('student.applications.index'));

        $this->assertSame(2, $profile->applications()->count());
        $this->assertTrue($profile->applications()->where('status', ApplicationStatus::Pending)->exists());
        $this->assertTrue($profile->applications()->where('status', ApplicationStatus::Expired)->exists());
    }

    public function test_student_cannot_apply_with_an_active_sponsorship(): void
    {
        Storage::fake('local');

        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create(['min_gpa' => 2.50]);

        $active = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'status' => ApplicationStatus::Ongoing,
        ]);
        $profile->update(['active_sponsorship_id' => $active->id]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertSessionHasErrors('application');

        $this->assertSame(1, $profile->applications()->count());
    }

    public function test_student_can_apply_when_previous_sponsorship_end_date_has_passed_even_if_status_is_ongoing(): void
    {
        Storage::fake('local');

        $profile = StudentProfile::factory()->verified()->create();

        // The program is still raw-Open, but its end_date has already lapsed.
        // No scheduled job flips the status to Expired, so this is the exact
        // window where a status-only lockout wrongly blocks the student.
        $expiredProgram = SponsorshipProgram::factory()->create([
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $active = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $expiredProgram->id,
            'status' => ApplicationStatus::Ongoing,
        ]);
        $profile->update(['active_sponsorship_id' => $active->id]);

        $this->assertFalse($profile->fresh()->hasActiveSponsorship());

        $program = SponsorshipProgram::factory()->create([
            'target_course' => $profile->course,
            'address_requirement' => 'Rural barangay in Davao Oriental',
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertRedirect(route('student.applications.index'))
            ->assertSessionHas('success', 'Application submitted successfully!');

        $this->assertSame(2, $profile->applications()->count());
        $this->assertTrue($profile->applications()->where('status', ApplicationStatus::Pending)->exists());
    }

    public function test_student_can_submit_application_with_required_documents(): void
    {
        Storage::fake('local');

        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'min_gpa' => 2.50,
            'target_course' => $profile->course,
            'address_requirement' => 'Rural barangay in Davao Oriental',
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), $this->applicationPayload($program->id))
            ->assertRedirect();

        $application = Application::query()->first();

        $this->assertNotNull($application);
        $this->assertSame(ApplicationStatus::Pending, $application->status);
        $this->assertSame(3, $application->documents()->count());
        $this->assertTrue(
            $application->documents->pluck('document_type')->contains(DocumentType::CertificateOfGrades),
        );
    }

    public function test_student_can_submit_application_with_new_document_field_names(): void
    {
        Storage::fake('public');

        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create([
            'min_gpa' => 2.50,
            'target_course' => $profile->course,
            'address_requirement' => 'Rural barangay in Davao Oriental',
        ]);

        $this->actingAsStudent($profile->user)
            ->post(route('student.applications.store'), [
                'sponsorship_program_id' => $program->id,
                'current_gpa' => '1.75',
                'current_address' => 'Purok 2, Barangay San Isidro, Mati City, Davao Oriental',
                'is_rural_submitted' => '1',
                'grade_slip' => UploadedFile::fake()->create('grade-slip.pdf', 100, 'application/pdf'),
                'proof_of_residence' => UploadedFile::fake()->create('residence.pdf', 100, 'application/pdf'),
                'barangay_certification' => UploadedFile::fake()->create('barangay.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect(route('student.applications.index'))
            ->assertSessionHas('success', 'Application submitted successfully!');

        $this->assertDatabaseHas('applications', [
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Pending->value,
        ]);
        $this->assertSame(3, Application::query()->first()->documents()->count());

        $this->actingAsStudent($profile->user)
            ->get(route('student.applications.index'))
            ->assertOk()
            ->assertSee($program->program_name)
            ->assertSee(ApplicationStatus::Pending->value);
    }

    public function test_fassg_can_create_open_and_close_programs(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $sponsor = Sponsor::factory()->create();

        $this->actingAs($fassg)->post(route('fassg.programs.store'), [
            'sponsor_id' => $sponsor->id,
            'program_name' => 'New Rural Grant',
            'category' => ProgramCategory::Group->value,
            'available_slots' => 12,
            'end_date' => now()->addMonth()->toDateString(),
            'min_gpa' => 2.50,
            'target_course' => null,
            'address_requirement' => 'Rural barangay',
        ])->assertRedirect(route('fassg.programs.index'));

        $program = SponsorshipProgram::query()->where('program_name', 'New Rural Grant')->first();
        $this->assertSame(ProgramStatus::Open, $program->status);
        $this->assertStringStartsWith(
            now()->addMonth()->toDateString(),
            (string) SponsorshipProgram::query()->whereKey($program->id)->value('end_date'),
        );

        $this->actingAs($fassg)
            ->patch(route('fassg.programs.close', $program))
            ->assertRedirect();

        $this->assertSame(ProgramStatus::Closed, $program->fresh()->status);
    }

    public function test_fassg_programs_page_filters_by_status(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        SponsorshipProgram::factory()->create(['program_name' => 'Open Grant', 'status' => ProgramStatus::Open]);
        SponsorshipProgram::factory()->create(['program_name' => 'Closed Grant', 'status' => ProgramStatus::Closed]);
        SponsorshipProgram::factory()->create(['program_name' => 'Expired Grant', 'status' => ProgramStatus::Expired]);

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index', ['status' => ProgramStatus::Open->value]))
            ->assertOk()
            ->assertSee('Open Grant')
            ->assertDontSee('Closed Grant')
            ->assertDontSee('Expired Grant');

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index', ['status' => ProgramStatus::Expired->value]))
            ->assertOk()
            ->assertSee('Expired Grant')
            ->assertDontSee('Open Grant')
            ->assertDontSee('Closed Grant');

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index', ['status' => ProgramStatus::Closed->value]))
            ->assertOk()
            ->assertSee('Closed Grant')
            ->assertSee('Expire Program &amp; Release Beneficiaries', false);
    }

    public function test_zero_slot_program_is_displayed_as_closed(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $program = SponsorshipProgram::factory()->create([
            'program_name' => 'Limbert Grant',
            'status' => ProgramStatus::Open,
            'available_slots' => 0,
            'end_date' => now()->addMonth(),
        ]);

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index'))
            ->assertOk()
            ->assertSee('Limbert Grant')
            ->assertSee('Closed');

        $this->assertSame(ProgramStatus::Open, $program->fresh()->status);
    }

    public function test_manual_status_is_preserved_before_future_end_date(): void
    {
        $closedProgram = SponsorshipProgram::factory()->create([
            'status' => ProgramStatus::Closed,
            'available_slots' => 5,
            'end_date' => now()->addMonth(),
        ]);
        $openProgram = SponsorshipProgram::factory()->create([
            'status' => ProgramStatus::Open,
            'available_slots' => 5,
            'end_date' => now()->addMonth(),
        ]);

        $this->assertSame(ProgramStatus::Closed, $closedProgram->effective_status);
        $this->assertSame(ProgramStatus::Open, $openProgram->effective_status);
    }

    public function test_fassg_programs_page_expires_past_end_date_programs(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create([
            'program_name' => 'Past End Date Grant',
            'status' => ProgramStatus::Open,
            'end_date' => now()->subDay(),
        ]);
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Approved,
        ]);
        $profile->update(['active_sponsorship_id' => $application->id]);

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index'))
            ->assertOk()
            ->assertSee('Past End Date Grant');

        $this->assertSame(ProgramStatus::Expired, $program->fresh()->status);
        $this->assertSame(ApplicationStatus::Expired, $application->fresh()->status);
        $this->assertNull($profile->fresh()->active_sponsorship_id);

        $this->actingAs($fassg)
            ->get(route('fassg.programs.index', ['status' => ProgramStatus::Expired->value]))
            ->assertOk()
            ->assertSee('Past End Date Grant');
    }

    public function test_fassg_can_update_program_status_and_end_date(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $program = SponsorshipProgram::factory()->create();

        $this->actingAs($fassg)
            ->put(route('fassg.programs.update', $program), [
                'sponsor_id' => $program->sponsor_id,
                'program_name' => $program->program_name,
                'category' => $program->category->value,
                'available_slots' => $program->available_slots,
                'min_gpa' => $program->min_gpa,
                'target_course' => $program->target_course,
                'address_requirement' => $program->address_requirement,
                'status' => ProgramStatus::Closed->value,
                'end_date' => now()->addWeek()->toDateString(),
            ])
            ->assertRedirect(route('fassg.programs.index'));

        $updated = $program->fresh();
        $this->assertSame(ProgramStatus::Closed, $updated->status);
        $this->assertSame(now()->addWeek()->toDateString(), $updated->end_date?->toDateString());
    }

    public function test_fassg_can_manually_expire_a_program(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create(['status' => ProgramStatus::Open]);
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Ongoing,
        ]);
        $profile->update(['active_sponsorship_id' => $application->id]);

        $this->actingAs($fassg)
            ->patch(route('fassg.programs.expire', $program))
            ->assertRedirect();

        $this->assertSame(ProgramStatus::Expired, $program->fresh()->status);
        $this->assertSame(ApplicationStatus::Expired, $application->fresh()->status);
        $this->assertNull($profile->fresh()->active_sponsorship_id);
    }

    public function test_updating_program_to_expired_cascades_to_approved_applications(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->create();
        $program = SponsorshipProgram::factory()->create(['status' => ProgramStatus::Closed]);
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'status' => ApplicationStatus::Approved,
        ]);
        $profile->update(['active_sponsorship_id' => $application->id]);

        $this->actingAs($fassg)
            ->put(route('fassg.programs.update', $program), [
                'sponsor_id' => $program->sponsor_id,
                'program_name' => $program->program_name,
                'category' => $program->category->value,
                'available_slots' => $program->available_slots,
                'status' => ProgramStatus::Expired->value,
                'end_date' => null,
                'min_gpa' => $program->min_gpa,
                'target_course' => $program->target_course,
                'address_requirement' => $program->address_requirement,
            ])
            ->assertRedirect(route('fassg.programs.index'));

        $this->assertSame(ProgramStatus::Expired, $program->fresh()->status);
        $this->assertSame(ApplicationStatus::Expired, $application->fresh()->status);
        $this->assertNull($profile->fresh()->active_sponsorship_id);
    }

    public function test_fassg_can_verify_and_reject_applications(): void
    {
        Storage::fake('local');

        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->verified()->create();
        $program = SponsorshipProgram::factory()->create(['min_gpa' => 2.50]);
        $application = Application::factory()->create([
            'student_profile_id' => $profile->id,
            'sponsorship_program_id' => $program->id,
            'gpa_submitted' => 1.75,
            'status' => ApplicationStatus::Pending,
        ]);

        foreach (DocumentType::requiredForApplication() as $type) {
            ApplicationDocument::query()->create([
                'application_id' => $application->id,
                'document_type' => $type,
                'file_path' => "application-documents/{$application->id}/{$type->value}.pdf",
                'file_name' => $type->value . '.pdf',
            ]);
        }

        $this->actingAs($fassg)->post(route('fassg.applications.create-batch'), [
            'batch_name' => 'Individual verification', 'sponsorship_program_id' => $program->id,
            'selected_applications' => [$application->id],
        ])->assertSessionHasNoErrors();
        $batch = GeneratedBatch::query()->sole();
        $this->patch(route('fassg.generated-batches.applications.verify', [$batch, $application]), [
            'confirm_eligibility' => '1',
            'grades_verified' => '1',
            'address_verified' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Verified, $application->fresh()->status);
        $this->assertNotNull($application->fresh()->verified_at);

        $this->actingAs($fassg)
            ->patch(route('fassg.applications.reject', $application), ['reason' => 'Incomplete barangay cert'])
            ->assertRedirect();

        $this->assertSame(ApplicationStatus::Rejected, $application->fresh()->status);
    }

    public function test_fassg_can_encode_fixed_list_and_verify_sle_fhe(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->verified()->create([
            'student_id_number' => '2024-00111',
        ]);
        $program = SponsorshipProgram::factory()->create();

        $this->actingAs($fassg)->post(route('fassg.fixed-lists.store'), [
            'sponsorship_program_id' => $program->id,
            'batch_name' => 'AY 2026 Batch A',
        ]);

        $list = FixedList::query()->first();

        $this->actingAs($fassg)->post(route('fassg.fixed-lists.items.store', $list), [
            'student_name' => $profile->user->name,
            'student_id_number' => '2024-00111',
            'course' => $profile->course,
            'year_level' => 3,
            'campus' => 'Main Campus (City of Mati)',
        ]);

        $item = FixedListItem::query()->first();

        $this->actingAs($fassg)
            ->patch(route('fassg.fixed-lists.items.verify', [$list, $item]))
            ->assertRedirect();

        $this->assertTrue($item->fresh()->is_sle_fhe_verified);
        $this->assertSame(FixedListItemStatus::Verified, $item->fresh()->status);
        $this->assertTrue($profile->fresh()->sleFheVerification()->exists());
    }

    public function test_fassg_cannot_verify_fixed_list_item_for_unverified_student(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $profile = StudentProfile::factory()->create([
            'student_id_number' => '2024-00222',
        ]);
        $list = FixedList::factory()->create(['status' => FixedListStatus::Draft]);
        $item = FixedListItem::factory()->create([
            'fixed_list_id' => $list->id,
            'student_id_number' => $profile->student_id_number,
            'is_sle_fhe_verified' => false,
            'status' => FixedListItemStatus::Pending,
        ]);

        $this->actingAs($fassg)
            ->patch(route('fassg.fixed-lists.items.verify', [$list, $item]))
            ->assertSessionHasErrors('verify');

        $this->assertFalse($item->fresh()->is_sle_fhe_verified);
    }

    public function test_fassg_can_create_fixed_list_with_csv_rows(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $program = SponsorshipProgram::factory()->create();
        $csv = UploadedFile::fake()->createWithContent(
            'students.csv',
            "student_name,student_id_number,course,year_level\nJane Doe,2024-00999,BSIT,2\nJohn Smith,2024-01000,BSHM,3\n",
        );

        $this->actingAs($fassg)
            ->post(route('fassg.fixed-lists.store'), [
                'sponsorship_program_id' => $program->id,
                'batch_name' => 'CSV Batch',
                'file' => $csv,
            ])
            ->assertRedirect();

        $list = FixedList::query()->where('batch_name', 'CSV Batch')->firstOrFail();

        $this->assertSame(2, $list->items()->count());
        $this->assertSame(2, $list->fresh()->total_names);
        $this->assertDatabaseHas('fixed_list_items', [
            'fixed_list_id' => $list->id,
            'student_id_number' => '2024-00999',
            'student_name' => 'Jane Doe',
        ]);
    }

    public function test_fassg_can_rename_and_delete_a_draft_fixed_list(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $program = SponsorshipProgram::factory()->create();
        $list = FixedList::factory()->create([
            'sponsorship_program_id' => $program->id,
            'uploaded_by_fassg_id' => $fassg->id,
            'status' => FixedListStatus::Draft,
        ]);

        $this->actingAs($fassg)
            ->get(route('fassg.fixed-lists.edit', $list))
            ->assertOk()
            ->assertSee('Rename Fixed List');

        $this->actingAs($fassg)
            ->put(route('fassg.fixed-lists.update', $list), ['batch_name' => 'Renamed Batch'])
            ->assertRedirect(route('fassg.fixed-lists.show', $list));

        $this->assertSame('Renamed Batch', $list->fresh()->batch_name);

        $this->actingAs($fassg)
            ->delete(route('fassg.fixed-lists.destroy', $list))
            ->assertRedirect(route('fassg.fixed-lists.index'));

        $this->assertSoftDeleted('fixed_lists', ['id' => $list->id]);
    }

    public function test_submitted_fixed_list_cannot_be_renamed_or_deleted(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $list = FixedList::factory()->create([
            'uploaded_by_fassg_id' => $fassg->id,
            'status' => FixedListStatus::Submitted,
        ]);

        $this->actingAs($fassg)
            ->put(route('fassg.fixed-lists.update', $list), ['batch_name' => 'Should Not Change'])
            ->assertForbidden();

        $this->actingAs($fassg)
            ->delete(route('fassg.fixed-lists.destroy', $list))
            ->assertForbidden();

        $this->assertSame($list->batch_name, $list->fresh()->batch_name);
    }

    public function test_fassg_can_set_eligible_academic_programs_on_create_and_update(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $sponsor = Sponsor::factory()->create();

        $it = AcademicProgram::factory()->create(['code' => 'BSIT', 'name' => 'BS Information Technology']);
        $cs = AcademicProgram::factory()->create(['code' => 'BSCS', 'name' => 'BS Computer Science']);

        $this->actingAs($fassg)->post(route('fassg.programs.store'), [
            'sponsor_id' => $sponsor->id,
            'program_name' => 'Tech Scholars Grant',
            'category' => ProgramCategory::Group->value,
            'available_slots' => 10,
            'target_course' => null,
            'academic_program_ids' => [$it->program_id, $cs->program_id],
        ])->assertRedirect(route('fassg.programs.index'));

        $program = SponsorshipProgram::query()->where('program_name', 'Tech Scholars Grant')->firstOrFail();

        $this->assertSame(
            [$it->program_id, $cs->program_id],
            $program->academicPrograms()->orderBy('program_id')->pluck('academic_programs.program_id')->all(),
        );
        $this->assertDatabaseHas('program_academic_program', [
            'sponsorship_program_id' => $program->id,
            'academic_program_id' => $it->program_id,
        ]);

        $this->actingAs($fassg)->put(route('fassg.programs.update', $program), [
            'sponsor_id' => $sponsor->id,
            'program_name' => 'Tech Scholars Grant',
            'category' => ProgramCategory::Group->value,
            'available_slots' => 10,
            'status' => ProgramStatus::Open->value,
            'academic_program_ids' => [$cs->program_id],
        ])->assertRedirect(route('fassg.programs.index'));

        $program->refresh();
        $this->assertSame(
            [$cs->program_id],
            $program->academicPrograms()->pluck('academic_programs.program_id')->all(),
        );
    }

    public function test_application_queue_uses_submission_order_without_gwa_priority(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $program = SponsorshipProgram::factory()->create(['available_slots' => 5]);

        $studentA = StudentProfile::factory()->verified()->create(['student_id_number' => '2024-00001']);
        $studentB = StudentProfile::factory()->verified()->create(['student_id_number' => '2024-00003']);
        $studentC = StudentProfile::factory()->verified()->create(['student_id_number' => '2024-00002']);

        // Submission date controls presentation even when qualifications differ.
        $appA = Application::factory()->create([
            'student_profile_id' => $studentA->id,
            'sponsorship_program_id' => $program->id,
            'gpa_submitted' => 2.25,
            'status' => ApplicationStatus::Pending,
            'submitted_at' => now()->subHours(5),
        ]);

        // A better GWA does not move this applicant ahead of others.
        $appB = Application::factory()->create([
            'student_profile_id' => $studentB->id,
            'sponsorship_program_id' => $program->id,
            'gpa_submitted' => 1.25,
            'status' => ApplicationStatus::Pending,
            'submitted_at' => now()->subHours(2),
        ]);

        // The most recent application follows earlier submissions.
        $appC = Application::factory()->create([
            'student_profile_id' => $studentC->id,
            'sponsorship_program_id' => $program->id,
            'gpa_submitted' => 1.25,
            'status' => ApplicationStatus::Pending,
            'submitted_at' => now()->subHours(1),
        ]);

        $response = $this->actingAs($fassg)
            ->get(route('fassg.applications.index', ['program_id' => $program->id]))
            ->assertOk()
            ->assertSee('Manual FASSG selection')
            ->assertDontSee('Ranked by GWA')
            ->assertDontSee('Top 5 Candidate');

        $apps = $response->viewData('pendingApplications');
        $this->assertSame($appA->id, $apps[0]->id);
        $this->assertSame($appB->id, $apps[1]->id);
        $this->assertSame($appC->id, $apps[2]->id);
        $this->assertDatabaseCount('generated_batch_items', 0);
        $this->assertDoesNotMatchRegularExpression(
            '/<input\\b(?=[^>]*class="[^"]*app-checkbox)[^>]*\\schecked\\b/s',
            $response->getContent(),
        );
    }

    public function test_program_can_save_year_5_and_unchecking_checkboxes_persists_empty_arrays(): void
    {
        $fassg = User::factory()->create(['role' => UserRole::Fassg]);
        $sponsor = Sponsor::factory()->create();

        $this->actingAs($fassg)->post(route('fassg.programs.store'), [
            'sponsor_id' => $sponsor->id,
            'program_name' => 'Engineering 5-Year Grant',
            'category' => ProgramCategory::Individual->value,
            'available_slots' => 10,
            'eligible_year_levels' => ['4', '5'],
            'eligible_campuses' => ['Main Campus (City of Mati)'],
            'required_documents' => ['Report Card / Certificate of Grades'],
        ])->assertRedirect(route('fassg.programs.index'));

        $program = SponsorshipProgram::query()->where('program_name', 'Engineering 5-Year Grant')->firstOrFail();
        $this->assertSame(['4', '5'], $program->eligible_year_levels);
        $this->assertSame(['Main Campus (City of Mati)'], $program->eligible_campuses);

        // Update program without passing checkboxes (all unchecked)
        $this->actingAs($fassg)->put(route('fassg.programs.update', $program), [
            'sponsor_id' => $sponsor->id,
            'program_name' => 'Engineering 5-Year Grant',
            'category' => ProgramCategory::Individual->value,
            'available_slots' => 10,
            'status' => ProgramStatus::Open->value,
            // Omit eligible_year_levels, eligible_campuses, required_documents
        ])->assertRedirect(route('fassg.programs.index'));

        $program->refresh();
        $this->assertSame([], $program->eligible_year_levels);
        $this->assertSame([], $program->eligible_campuses);
        $this->assertSame([], $program->required_documents);
    }

    /**
     * @return array<string, mixed>
     */
    private function applicationPayload(int $programId): array
    {
        return [
            'sponsorship_program_id' => $programId,
            'gpa_submitted' => '1.75',
            'address_submitted' => 'Purok 2, Barangay San Isidro, Mati City, Davao Oriental',
            'is_rural_submitted' => '1',
            'certificate_of_grades' => UploadedFile::fake()->create('cog.pdf', 100, 'application/pdf'),
            'proof_of_residence' => UploadedFile::fake()->create('residence.pdf', 100, 'application/pdf'),
            'barangay_cert' => UploadedFile::fake()->create('barangay.pdf', 100, 'application/pdf'),
        ];
    }
}
