@php
    // Determine the eligible academic programs list from $program->courses, $program->eligible_courses, pivot relation, or target_course
    $coursesCollection = collect();

    if (isset($program->eligible_courses) && filled($program->eligible_courses)) {
        $coursesCollection = is_iterable($program->eligible_courses)
            ? collect($program->eligible_courses)
            : collect([$program->eligible_courses]);
    } elseif (isset($program->courses) && filled($program->courses)) {
        $coursesCollection = is_iterable($program->courses)
            ? collect($program->courses)
            : collect([$program->courses]);
    } elseif ($program->relationLoaded('academicPrograms') ? $program->academicPrograms->isNotEmpty() : $program->academicPrograms()->exists()) {
        $coursesCollection = $program->academicPrograms;
    } elseif (filled($program->target_course)) {
        $coursesCollection = collect(explode(',', (string) $program->target_course));
    }

    $courseDisplayNames = $coursesCollection->map(function ($c) {
        if (is_object($c)) {
            return $c->name ?: ($c->code ?: (string) $c);
        }
        return trim((string) $c);
    })->filter()->values();

    $deadline = $program->application_deadline;
    $isApplicationClosed = $program->isApplicationClosed();
    $hasActiveGrant = $hasActiveSponsorship ?? false;
    $blockingApplication = $blockingApplications[$program->id] ?? null;
    $hasRejectedApplication = isset($rejectedProgramIds[$program->id]);
    $assessment = $eligibilityAssessments[$program->id] ?? [
        'status' => 'evidence_required',
        'reasons' => [],
        'profile_evidence' => ['Complete your student profile before applying.'],
        'application_evidence' => [],
        'can_continue' => false,
    ];
    $availabilityStatus = $isApplicationClosed ? 'Closed' : $program->effective_status->value;
    $assessmentDetails = $assessment['status'] === 'ineligible'
        ? $assessment['reasons']
        : $assessment['profile_evidence'];
@endphp

<div class="col-12 col-md-6 col-lg-4">
    <div class="card sf-card sf-program-card h-100">
        <div class="card-body p-4 d-flex flex-column min-w-0">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="badge rounded-2 px-2 py-1 fw-medium"
                    style="background-color: rgba(15, 41, 66, 0.08) !important; color: #0F2942 !important;">
                    {{ $program->category->value }}
                </span>
                <x-status-badge :status="$availabilityStatus" />
            </div>

            <h3 class="h6 sf-heading mb-1 text-break sf-program-title">{{ $program->program_name }}</h3>
            <div class="small text-secondary mb-3 text-break d-flex align-items-center gap-1.5">
                <i class="bi bi-building flex-shrink-0" aria-hidden="true"></i>
                <span>{{ $program->sponsor->company_organization_name }}</span>
            </div>

            <ul class="list-unstyled small mb-2">
                <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                    <span class="text-secondary">Available slots</span>
                    <span class="fw-semibold">{{ $program->available_slots }}</span>
                </li>
                @if ($program->min_gpa)
                    <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                        <span class="text-secondary">Minimum GPA</span>
                        <span class="fw-semibold">{{ number_format($program->min_gpa, 2) }}</span>
                    </li>
                @endif
                <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                    <span class="text-secondary">Academic program</span>
                    <span class="fw-semibold text-end text-break">
                        @if ($courseDisplayNames->isNotEmpty())
                            {{ $courseDisplayNames->implode(', ') }}
                        @else
                            <span class="text-secondary fw-medium">All Academic Programs</span>
                        @endif
                    </span>
                </li>
                @php
                    $eligibleYearLevels = $program->eligible_year_levels ?? [];
                @endphp
                <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                    <span class="text-secondary">Target year level</span>
                    <span class="fw-semibold text-end text-break">
                        @if (!empty($eligibleYearLevels))
                            {{ implode(', ', array_map(fn($y) => "Year {$y}", (array) $eligibleYearLevels)) }}
                        @else
                            <span class="text-secondary fw-medium">All Year Levels</span>
                        @endif
                    </span>
                </li>
                @php
                    $eligibleCampuses = $program->eligible_campuses ?? [];
                @endphp
                <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                    <span class="text-secondary">Target campus</span>
                    <span class="fw-semibold text-end text-break">
                        @if (!empty($eligibleCampuses))
                            {{ implode(', ', (array) $eligibleCampuses) }}
                        @else
                            <span class="text-secondary fw-medium">All Campuses Allowed</span>
                        @endif
                    </span>
                </li>
                @if ($program->address_requirement || filled($program->target_province) || filled($program->target_municipality))
                    <li class="d-flex justify-content-between gap-3 py-1.5">
                        <span class="text-secondary">Address requirement</span>
                        <span class="fw-semibold text-end text-break">
                            {{ trim(implode(', ', array_filter([
                                $program->address_requirement,
                                filled($program->target_municipality) ? (string) $program->target_municipality : null,
                                filled($program->target_province) ? (string) $program->target_province : null,
                            ]))) }}
                        </span>
                    </li>
                @endif
                @if ($deadline)
                    <li class="d-flex justify-content-between gap-3 py-1.5 border-bottom">
                        <span class="text-secondary"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Application Deadline</span>
                        <span class="fw-semibold text-end">{{ $deadline->format('M j, Y') }}</span>
                    </li>
                @endif
            </ul>

            <div class="mt-auto pt-2">
                @if (!$blockingApplication && !$hasRejectedApplication && !$hasActiveGrant)
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2 small">
                        <span class="text-secondary fw-semibold">Student eligibility</span>
                        @if ($assessment['status'] === 'eligible')
                            <span class="badge text-bg-success">Eligible</span>
                        @elseif ($assessment['status'] === 'ineligible')
                            <span class="badge text-bg-danger">Not Eligible</span>
                        @elseif ($assessment['profile_evidence'] !== [])
                            <span class="badge text-bg-warning">Profile Review Needed</span>
                        @else
                            <span class="badge text-bg-success">Eligible to Apply</span>
                        @endif
                    </div>
                @endif

                @if (!$blockingApplication && !$hasRejectedApplication && !$hasActiveGrant
                    && $availabilityStatus === 'Open' && $program->available_slots > 0
                    && $assessment['status'] !== 'ineligible'
                    && $assessment['profile_evidence'] === []
                    && $assessment['application_evidence'] !== [])
                    <p class="sf-application-requirements small text-secondary mb-2" role="note">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                        <span><span class="fw-semibold">Application requirements:</span>
                            {{ implode(' ', $assessment['application_evidence']) }}
                        </span>
                    </p>
                @endif

                @if ($blockingApplication)
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="small text-secondary fw-semibold">Application status</span>
                        <x-student-application-status-badge :status="$blockingApplication->status" />
                    </div>
                    <a href="{{ route('student.applications.show', $blockingApplication) }}"
                        class="btn btn-sf-navy sf-program-card-btn w-100 fw-semibold">
                        <i class="bi bi-eye me-1" aria-hidden="true"></i>View Application
                    </a>
                @elseif ($hasRejectedApplication)
                    <div class="sf-eligibility-note sf-eligibility-note-ineligible mb-2" role="status">
                        <span class="fw-semibold">Not Eligible</span>
                        <span class="d-block small">A previous application to this program was rejected; re-application is not available.</span>
                    </div>
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100 fw-semibold" disabled>
                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Re-application Not Allowed
                    </button>
                @elseif ($hasActiveGrant)
                    <div class="sf-eligibility-note sf-eligibility-note-evidence mb-2" role="status">
                        An active sponsorship is already recorded for your profile. You may apply again after it expires.
                    </div>
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled
                        title="You already have an active approved sponsorship.">
                        <i class="bi bi-lock me-1" aria-hidden="true"></i>Active Sponsorship Lock
                    </button>
                @elseif ($availabilityStatus !== 'Open' || $program->available_slots <= 0)
                    @if ($assessmentDetails !== [])
                        <div class="sf-eligibility-note {{ $assessment['status'] === 'ineligible' ? 'sf-eligibility-note-ineligible' : 'sf-eligibility-note-evidence' }} mb-2" role="status">
                            <span class="fw-semibold">
                                {{ $assessment['status'] === 'ineligible' ? 'Not Eligible' : 'Additional Profile Information Required' }}
                            </span>
                            @foreach ($assessmentDetails as $reason)
                                <span class="d-block small">{{ $reason }}</span>
                            @endforeach
                        </div>
                    @endif
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled>
                        <i class="bi bi-calendar-x me-1" aria-hidden="true"></i>
                        {{ $program->available_slots <= 0 ? 'No Slots Available' : 'Applications Closed' }}
                    </button>
                @elseif ($assessment['status'] === 'ineligible')
                    <div class="sf-eligibility-note sf-eligibility-note-ineligible mb-2" role="status">
                        <span class="fw-semibold">Not Eligible</span>
                        @foreach ($assessment['reasons'] as $reason)
                            <span class="d-block small">{{ $reason }}</span>
                        @endforeach
                    </div>
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled>
                        <i class="bi bi-lock me-1" aria-hidden="true"></i>Not Eligible
                    </button>
                @elseif ($assessment['status'] === 'evidence_required' && $assessment['profile_evidence'] !== [])
                    <div class="sf-eligibility-note sf-eligibility-note-evidence mb-2" role="status">
                        <span class="fw-semibold">Additional Profile Information Required</span>
                        @foreach ($assessment['profile_evidence'] as $reason)
                            <span class="d-block small">{{ $reason }}</span>
                        @endforeach
                        @if ($isVerified)
                            <span class="d-block small">Verified profile corrections require FASSG review.</span>
                        @endif
                    </div>
                    <a href="{{ route('student.sle-fhe') }}" class="btn btn-outline-secondary sf-program-card-btn w-100">
                        <i class="bi bi-person-vcard me-1" aria-hidden="true"></i>
                        {{ $isVerified ? 'Review Profile Details' : 'Complete SLE-FHE Verification' }}
                    </a>
                @else
                    <a href="{{ route('student.applications.create', ['sponsorshipProgram' => $program->id]) }}"
                        class="btn btn-sf-navy sf-program-card-btn w-100 fw-semibold">
                        <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Apply Now
                    </a>
                @endif
            </div>
        </div>
    </div>
</div>
