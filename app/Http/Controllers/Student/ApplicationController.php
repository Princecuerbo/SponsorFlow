<?php

namespace App\Http\Controllers\Student;

use App\Enums\ApplicationStatus;
use App\Enums\DocumentType;
use App\Enums\ProgramStatus;
use App\Http\Controllers\Concerns\ResolvesModuleContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\StoreApplicationRequest;
use App\Models\Application;
use App\Models\SponsorshipProgram;
use App\Models\StudentProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ApplicationController extends Controller
{
    use ResolvesModuleContext;

    public function programs(Request $request): View
    {
        $profile = $this->studentProfile($request, required: false);
        $profile?->loadMissing(['sleFheVerification', 'sleFheRequest']);
        $isVerified = $profile?->isSleFheVerified() ?? false;

        $query = SponsorshipProgram::query()
            ->whereIn('status', [ProgramStatus::Open->value, ProgramStatus::Closed->value])
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', today()))
            ->with(['sponsor', 'academicPrograms']);

        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($query) use ($search): void {
                $query->where('program_name', 'like', "%{$search}%")
                    ->orWhereHas('sponsor', function ($sponsorQuery) use ($search): void {
                        $sponsorQuery->where('company_organization_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        $programs = $query->latest()->get();
        $programIds = $programs->modelKeys();

        // Provide each card its slot count from one aggregate query instead of
        // letting the available-slots accessor issue one count query per card.
        $slotCounts = collect();
        if ($programIds !== []) {
            $slotCounts = Application::query()
                ->whereIn('sponsorship_program_id', $programIds)
                ->select('sponsorship_program_id')
                ->selectRaw('COUNT(DISTINCT CASE WHEN status = ? THEN student_profile_id END) AS approved_count', [ApplicationStatus::Approved->value])
                ->selectRaw('COUNT(DISTINCT CASE WHEN status IN (?, ?) OR (status = ? AND approved_at IS NOT NULL) THEN student_profile_id END) AS previously_approved_count', [
                    ApplicationStatus::Approved->value,
                    ApplicationStatus::Ongoing->value,
                    ApplicationStatus::Expired->value,
                ])
                ->groupBy('sponsorship_program_id')
                ->get()
                ->keyBy('sponsorship_program_id');

            foreach ($programs as $program) {
                $counts = $slotCounts->get($program->id);
                $program->setAttribute(
                    'approved_count',
                    (int) ($program->status === ProgramStatus::Open
                        ? ($counts?->approved_count ?? 0)
                        : ($counts?->previously_approved_count ?? 0)),
                );
            }
        }

        $blockingApplications = collect();
        $rejectedProgramIds = [];
        $eligibilityAssessments = [];
        if ($profile !== null && $programIds !== []) {
            $blockingStatuses = [
                ApplicationStatus::Pending->value,
                ApplicationStatus::Verified->value,
                ApplicationStatus::Approved->value,
                ApplicationStatus::Ongoing->value,
                ApplicationStatus::ResubmissionRequested->value,
            ];
            $blockingApplications = $profile->applications()
                ->whereIn('sponsorship_program_id', $programIds)
                ->whereIn('status', $blockingStatuses)
                ->latest()
                ->get()
                ->unique('sponsorship_program_id')
                ->keyBy('sponsorship_program_id');

            $rejectedProgramIds = $profile->applications()
                ->whereIn('sponsorship_program_id', $programIds)
                ->whereIn('status', [ApplicationStatus::Rejected->value, 'rejected', 'REJECTED'])
                ->distinct()
                ->pluck('sponsorship_program_id')
                ->mapWithKeys(fn ($id) => [(int) $id => true])
                ->all();

            foreach ($programs as $program) {
                $eligibilityAssessments[$program->id] = $program->assessStudentEligibility($profile, $isVerified);
            }
        }

        $hasActiveGrant = $profile?->hasActiveSponsorship() ?? false;

        return view('student.programs.index', [
            'user' => $this->actor($request),
            'profile' => $profile,
            'programs' => $programs,
            'hasActiveSponsorship' => $hasActiveGrant,
            'isVerified' => $isVerified,
            'blockingApplications' => $blockingApplications,
            'rejectedProgramIds' => $rejectedProgramIds,
            'eligibilityAssessments' => $eligibilityAssessments,
        ]);
    }

    public function checkEligibility(Request $request, SponsorshipProgram $sponsorshipProgram): JsonResponse
    {
        $profile = $this->studentProfile($request, required: false);

        if ($profile === null || ! $profile->isSleFheVerified()) {
            return response()->json([
                'is_eligible' => false,
                'status' => 'verification_required',
                'can_continue' => false,
                'reasons' => ['Complete SLE-FHE verification before applying.'],
                'redirect' => route('student.sle-fhe'),
            ], 403);
        }

        if ($sponsorshipProgram->hasRejectedApplicationForStudent($profile->id)) {
            return response()->json([
                'is_eligible' => false,
                'status' => 'ineligible',
                'can_continue' => false,
                'reasons' => ['You cannot re-apply to this sponsorship program as your previous application was rejected.'],
            ]);
        }

        $profile->loadMissing(['sleFheVerification', 'sleFheRequest']);
        return response()->json($sponsorshipProgram->assessStudentEligibility($profile, true));
    }

    public function create(Request $request, string $id): View|RedirectResponse
    {
        $program = SponsorshipProgram::with('academicPrograms')->findOrFail($id);
        $profile = $this->studentProfile($request);
        $student = $profile;

        if (! $profile->isSleFheVerified()) {
            return redirect()
                ->route('student.sle-fhe')
                ->with('warning', 'Complete SLE-FHE verification before starting a sponsorship application.');
        }

        if ($program->isApplicationClosed()) {
            return redirect()
                ->route('student.programs.index')
                ->with('error', 'The application deadline for this program has passed.');
        }

        if ($program->hasRejectedApplicationForStudent($student->id)) {
            return redirect()
                ->route('student.programs.index')
                ->with('error', 'You cannot re-apply to this sponsorship program as your previous application was rejected.');
        }

        // Check for strictly active grants
        $hasActiveGrant = $student->hasActiveSponsorship();

        if ($hasActiveGrant) {
            return back()->with('error', 'You already have an active sponsorship. New applications are disabled until your current grant expires.');
        }

        $blockingApplication = $program->blockingApplicationForStudent($student->id);

        if ($blockingApplication !== null) {
            return redirect()
                ->route('student.applications.show', $blockingApplication)
                ->with('error', 'You already have an active or pending application for this program. Its current status is shown below.');
        }

        if ($this->hasBlockingApplication($profile)) {
            return redirect()
                ->route('student.programs.index')
                ->with('error', 'You already have an active or pending sponsorship application.');
        }

        if (! $program->isOpen() || $program->available_slots < 1) {
            return redirect()
                ->route('student.programs.index')
                ->with('error', 'This sponsorship program is closed or has no remaining slots.');
        }

        $profile->loadMissing(['sleFheVerification', 'sleFheRequest']);
        $eligibility = $program->assessStudentEligibility($profile, true);

        if ($eligibility['status'] === 'ineligible') {
            return redirect()
                ->route('student.programs.index')
                ->with('error', $eligibility['reasons'][0] ?? 'Your verified profile does not meet this program’s requirements.');
        }

        if ($eligibility['profile_evidence'] !== []) {
            return redirect()
                ->route('student.sle-fhe')
                ->with('error', 'Your verified profile needs review before applying: '.$eligibility['profile_evidence'][0]);
        }

        $program->load('sponsor');

        $programRequiresRural = filled($program->address_requirement)
            && str_contains(strtolower($program->address_requirement), 'rural');
        $programRequiresUrban = filled($program->address_requirement)
            && str_contains(strtolower($program->address_requirement), 'urban');

        return view('student.applications.create', [
            'user' => $this->actor($request),
            'profile' => $profile,
            'program' => $program,
            'programRequiresRural' => $programRequiresRural,
            'programRequiresUrban' => $programRequiresUrban,
        ]);
    }

    public function index(Request $request): View
    {
        $profile = $this->studentProfile($request);

        $applications = $profile->applications()
            ->with(['sponsorshipProgram.sponsor', 'documents'])
            ->latest()
            ->get();

        return view('student.applications.index', [
            'user' => $this->actor($request),
            'profile' => $profile,
            'applications' => $applications,
            'hasActiveSponsorship' => $profile->hasActiveSponsorship(),
        ]);
    }

    public function show(Request $request, Application $application): View
    {
        $profile = $this->studentProfile($request);
        $this->assertOwnsApplication($profile->id, $application);

        $application->load(['sponsorshipProgram.sponsor', 'documents']);

        return view('student.applications.show', [
            'user' => $this->actor($request),
            'application' => $application,
        ]);
    }

    public function store(StoreApplicationRequest $request): RedirectResponse
    {
        $profile = $this->studentProfile($request);
        $student = $profile;

        if (! $profile->isSleFheVerified()) {
            return redirect()
                ->route('student.sle-fhe')
                ->with('warning', 'Complete SLE-FHE verification before submitting a sponsorship application.');
        }

        // Check for strictly active grants
        $hasActiveGrant = $student->hasActiveSponsorship();

        if ($hasActiveGrant) {
            return back()
                ->withErrors(['application' => 'You already have an active sponsorship. New applications are disabled until your current grant expires.'])
                ->withInput();
        }

        if ($this->hasBlockingApplication($profile)) {
            return back()
                ->withErrors([
                    'application' => 'You already have an active sponsorship and cannot submit another application.',
                ])
                ->withInput();
        }

        if (! $profile->hasCompleteIdentity()) {
            return redirect()
                ->route('student.verification.show')
                ->withErrors([
                    'student_id_number' => 'Verify your student ID before applying.',
                ]);
        }

        $program = SponsorshipProgram::query()->findOrFail($request->integer('sponsorship_program_id'));

        if ($program->isApplicationClosed()) {
            return back()
                ->withErrors(['application' => 'The application deadline for this program has passed.'])
                ->withInput();
        }

        if ($program->blockingApplicationForStudent($student->id) !== null) {
            return back()
                ->withErrors(['application' => 'You have an active or pending application for this program.'])
                ->withInput();
        }

        $userId = $request->user()?->id ?? auth()->id();
        $hasRejectedApplication = Application::query()
            ->where('sponsorship_program_id', $program->id)
            ->where(function ($q) use ($student, $userId): void {
                $q->where('student_profile_id', $student->id);
                if ($userId) {
                    $q->orWhereHas('studentProfile', fn($sq) => $sq->where('user_id', $userId));
                }
            })
            ->where(function ($query): void {
                $query->where('status', ApplicationStatus::Rejected)
                    ->orWhere('status', 'rejected')
                    ->orWhere('status', 'REJECTED');
            })
            ->exists();

        if ($hasRejectedApplication) {
            return back()
                ->withErrors(['application' => 'You cannot re-apply to this sponsorship program as your previous application was rejected.'])
                ->with('error', 'You cannot re-apply to this sponsorship program as your previous application was rejected.')
                ->withInput();
        }

        $program->loadMissing('academicPrograms');
        $profile->loadMissing(['sleFheVerification', 'sleFheRequest']);
        if (! $program->isOpen() || $program->available_slots < 1) {
            return back()->withErrors(['application' => 'This sponsorship program is closed or has no remaining slots.'])->withInput();
        }

        $eligibility = $program->assessStudentEligibility($profile, true);

        if ($eligibility['status'] === 'ineligible') {
            return redirect()
                ->route('student.programs.index')
                ->with('error', $eligibility['reasons'][0] ?? 'Your verified profile does not meet this program’s requirements.');
        }

        if ($eligibility['profile_evidence'] !== []) {
            return redirect()
                ->route('student.sle-fhe')
                ->withErrors(['application' => $eligibility['profile_evidence'][0]]);
        }

        $eligibilityErrors = $program->eligibilityErrors(
            $profile,
            (float) $request->input('current_gpa', $request->input('gpa_submitted')),
            (string) $request->input('current_address', $request->input('address_submitted')),
            $request->boolean('is_rural_submitted'),
            false,
        );

        if ($eligibilityErrors !== []) {
            return back()->withErrors(['application' => $eligibilityErrors])->withInput();
        }

        try {
            $application = DB::transaction(function () use ($request, $profile, $program) {
                // Serialize submissions per student so concurrent requests cannot
                // both pass the duplicate checks and create competing applications.
                $lockedProfile = StudentProfile::query()->lockForUpdate()->findOrFail($profile->id);
                $lockedProgram = SponsorshipProgram::query()->findOrFail($program->id);
                $lockedProgram->load('academicPrograms');
                $lockedProfile->loadMissing(['sleFheVerification', 'sleFheRequest']);

                if ($lockedProgram->isApplicationClosed()) {
                    throw ValidationException::withMessages([
                        'application' => 'The application deadline for this program has passed.',
                    ]);
                }

                if (! $lockedProfile->isSleFheVerified()) {
                    throw ValidationException::withMessages([
                        'application' => 'Complete SLE-FHE verification before applying.',
                    ]);
                }

                if (! $lockedProfile->hasCompleteIdentity()) {
                    throw ValidationException::withMessages([
                        'student_id_number' => 'Verify your student ID before applying.',
                    ]);
                }

                if ($lockedProfile->hasActiveSponsorship()) {
                    throw ValidationException::withMessages([
                        'application' => 'You already have an active sponsorship. New applications are disabled until your current grant expires.',
                    ]);
                }

                if (! $lockedProgram->isOpen() || $lockedProgram->available_slots < 1) {
                    throw ValidationException::withMessages([
                        'application' => 'This sponsorship program is closed or has no remaining slots.',
                    ]);
                }

                $eligibility = $lockedProgram->assessStudentEligibility($lockedProfile, $lockedProfile->isSleFheVerified());

                if ($eligibility['status'] === 'ineligible') {
                    throw ValidationException::withMessages([
                        'application' => $eligibility['reasons'][0] ?? 'Your verified profile does not meet this program’s requirements.',
                    ]);
                }

                if ($eligibility['profile_evidence'] !== []) {
                    throw ValidationException::withMessages([
                        'application' => $eligibility['profile_evidence'][0],
                    ]);
                }

                if ($this->hasBlockingApplication($lockedProfile)) {
                    throw ValidationException::withMessages([
                        'application' => 'You already have an active sponsorship and cannot submit another application.',
                    ]);
                }

                if ($lockedProgram->blockingApplicationForStudent($lockedProfile->id) !== null) {
                    throw ValidationException::withMessages([
                        'application' => 'You have an active or pending application for this program.',
                    ]);
                }

                $userId = $request->user()?->id ?? auth()->id();
                $hasRejectedApplication = Application::query()
                    ->where('sponsorship_program_id', $lockedProgram->id)
                    ->where(function ($q) use ($lockedProfile, $userId): void {
                        $q->where('student_profile_id', $lockedProfile->id);
                        if ($userId) {
                            $q->orWhereHas('studentProfile', fn ($sq) => $sq->where('user_id', $userId));
                        }
                    })
                    ->where(function ($query): void {
                        $query->where('status', ApplicationStatus::Rejected)
                            ->orWhere('status', 'rejected')
                            ->orWhere('status', 'REJECTED');
                    })
                    ->exists();

                if ($hasRejectedApplication) {
                    throw ValidationException::withMessages([
                        'application' => 'You cannot re-apply to this sponsorship program as your previous application was rejected.',
                    ]);
                }

                $application = $lockedProfile->applications()->create([
                    'sponsorship_program_id' => $lockedProgram->id,
                    'gpa_submitted' => $request->input('current_gpa', $request->input('gpa_submitted')),
                    'address_submitted' => $request->input('current_address', $request->input('address_submitted')),
                    'is_rural_submitted' => $request->boolean('is_rural_submitted'),
                    'employee_name' => $request->input('employee_name'),
                    'employee_id_number' => $request->input('employee_id_number'),
                    'employee_relationship' => $request->input('employee_relationship'),
                    'status' => ApplicationStatus::Pending,
                    'submitted_at' => now(),
                ]);

                $fileMappings = [
                    'grade_slip' => DocumentType::CertificateOfGrades,
                    'certificate_of_grades' => DocumentType::CertificateOfGrades,
                    'indigency_doc' => DocumentType::CertificateOfIndigency,
                    'cor_doc' => DocumentType::CertificateOfRegistration,
                    'proof_of_residence' => DocumentType::ProofOfResidence,
                    'barangay_certification' => DocumentType::BarangayCertificate,
                    'barangay_cert' => DocumentType::BarangayCertificate,
                    'employee_id_doc' => DocumentType::EmployeeProofOfKinship,
                ];

                foreach ($fileMappings as $field => $type) {
                    if ($request->hasFile($field)) {
                        $file = $request->file($field);
                        $path = $file->store('applications/documents', 'local');

                        $application->documents()->create([
                            'document_type' => $type->value,
                            'file_path' => $path,
                            'file_name' => $file->getClientOriginalName(),
                        ]);
                    }
                }

                return $application;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()
                ->withErrors(['application' => 'Unable to submit the application. Please try again.'])
                ->withInput();
        }

        $this->audit($request, 'student.application.submitted', 'applications');

        return redirect()
            ->route('student.applications.index')
            ->with('success', 'Application submitted successfully!');
    }

    public function downloadDocument(Request $request, Application $application, string $documentType): StreamedResponse
    {
        $profile = $this->studentProfile($request);
        $this->assertOwnsApplication($profile->id, $application);

        $type = DocumentType::tryFrom($documentType);
        abort_unless($type !== null, 404, 'Document type not found.');
        $document = $application->documents()->where('document_type', $type)->firstOrFail();

        abort_unless(Storage::disk('local')->exists($document->file_path), 404, 'Document file not found.');
        $fileContents = Storage::disk('local')->get($document->file_path);

        return response()->streamDownload(
            static function () use ($fileContents): void {
                echo $fileContents;
            },
            $document->file_name,
        );
    }

    public function resubmit(Request $request, Application $application): RedirectResponse
    {
        $profile = $this->studentProfile($request);
        $this->assertOwnsApplication($profile->id, $application);

        if ($application->status !== ApplicationStatus::ResubmissionRequested) {
            return back()->withErrors(['application' => 'This application is not awaiting document resubmission.']);
        }

        $validated = $request->validate([
            'documents' => ['sometimes', 'array'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);

        $validKeys = collect(DocumentType::cases())
            ->map(fn(DocumentType $type): string => DocumentType::canonicalValue($type))
            ->unique()
            ->values()
            ->all();

        $files = array_intersect_key((array) ($validated['documents'] ?? []), array_flip($validKeys));

        if ($files === []) {
            return back()
                ->withErrors(['documents' => 'Upload at least one corrected document to resubmit.'])
                ->withInput();
        }

        try {
            DB::transaction(function () use ($application, $files): void {
                foreach ($files as $documentType => $file) {
                    $canon = DocumentType::canonicalValue((string) $documentType);

                    $existing = $application->documents->first(
                        fn($doc): bool => DocumentType::canonicalValue($doc->document_type) === $canon,
                    );

                    $newPath = $file->store('applications/documents', 'local');
                    $payload = [
                        'document_type' => $canon,
                        'file_path' => $newPath,
                        'file_name' => $file->getClientOriginalName(),
                    ];

                    if ($existing) {
                        $oldPath = $existing->file_path;
                        $existing->update($payload);

                        if ($oldPath && $oldPath !== $newPath) {
                            Storage::disk('local')->delete($oldPath);
                        }
                    } else {
                        $application->documents()->create($payload);
                    }
                }

                $application->update([
                    'status' => ApplicationStatus::Pending,
                    'resubmission_notes' => null,
                    'requested_documents' => null,
                    'verified_at' => null,
                ]);
            });
        } catch (Throwable $exception) {
            report($exception);

            return back()
                ->withErrors(['application' => 'Unable to resubmit the documents. Please try again.'])
                ->withInput();
        }

        $this->audit($request, 'student.application.resubmitted', 'applications');

        return back()->with('success', 'Documents resubmitted successfully. Your application is now back under review.');
    }

    private function assertOwnsApplication(int $studentProfileId, Application $application): void
    {
        abort_unless((int) $application->student_profile_id === $studentProfileId, 403, 'You are not authorized to access this application.');
    }

    private function hasBlockingApplication($profile): bool
    {
        if ($profile === null) {
            return false;
        }

        return $profile->applications()
            ->whereIn('status', [
                ApplicationStatus::Verified,
                ApplicationStatus::Approved,
                ApplicationStatus::Ongoing,
            ])
            ->whereHas('sponsorshipProgram', function ($query) {
                $query->where('status', '!=', 'Expired')
                    ->where(function ($q) {
                        $q->whereNull('end_date')
                            ->orWhere('end_date', '>=', now()->toDateString());
                    });
            })
            ->exists();
    }
}
