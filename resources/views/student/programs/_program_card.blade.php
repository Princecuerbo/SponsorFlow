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
    $hasActiveGrant = $hasActiveSponsorship ?? ($profile ? $profile->hasActiveSponsorship() : false);
    $blockingApplication = $profile ? $program->blockingApplicationForStudent($profile->id) : null;
@endphp

<div class="col-12 col-md-6 col-lg-4">
    <div class="card sf-card sf-program-card h-100">
        <div class="card-body p-4 d-flex flex-column min-w-0">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="badge rounded-2 px-2 py-1 fw-medium"
                    style="background-color: rgba(15, 41, 66, 0.08) !important; color: #0F2942 !important;">
                    {{ $program->category->value }}
                </span>
                <x-status-badge :status="$program->status" />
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
                @if ($blockingApplication)
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="small text-secondary fw-semibold">Application status</span>
                        <x-student-application-status-badge :status="$blockingApplication->status" />
                    </div>
                    <a href="{{ route('student.applications.show', $blockingApplication) }}"
                        class="btn btn-sf-navy sf-program-card-btn w-100 fw-semibold">
                        <i class="bi bi-eye me-1" aria-hidden="true"></i>View Application
                    </a>
                @elseif ($profile && $program->hasRejectedApplicationForStudent($profile->id))
                    <button type="button" class="btn btn-outline-danger sf-program-card-btn w-100 fw-semibold" disabled
                        title="You cannot re-apply to this sponsorship program as your previous application was rejected.">
                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Rejected - Re-application Not Allowed
                    </button>
                @elseif ($program->available_slots <= 0)
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled>
                        <i class="bi bi-lock me-1" aria-hidden="true"></i>No Slots Available
                    </button>
                @elseif ($hasActiveGrant)
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled
                        title="You already have an active approved sponsorship.">
                        <i class="bi bi-lock me-1" aria-hidden="true"></i>Active Sponsorship Lock
                    </button>
                @elseif (($profile?->sle_fhe_status ?? null) !== 'Verified')
                    <button type="button" class="btn btn-outline-secondary sf-program-card-btn w-100" disabled
                        title="Applications are unavailable for this program.">
                        <i class="bi bi-lock me-1" aria-hidden="true"></i>Applications Unavailable
                    </button>
                @elseif ($isApplicationClosed)
                    <div class="text-center py-2">
                        <span class="badge rounded-2 px-3 py-2 fw-semibold"
                            style="background-color: rgba(108, 117, 125, 0.12) !important; color: #6c757d !important;">
                            <i class="bi bi-calendar-x me-1" aria-hidden="true"></i>Applications Closed
                        </span>
                    </div>
                @else
                    <a href="{{ route('student.applications.create', ['sponsorshipProgram' => $program->id]) }}"
                        class="btn btn-sf-navy sf-program-card-btn w-100 fw-semibold apply-now-btn"
                        data-check-url="{{ route('api.programs.check-eligibility', ['sponsorshipProgram' => $program->id]) }}"
                        data-apply-url="{{ route('student.applications.create', ['sponsorshipProgram' => $program->id]) }}">
                        <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Apply Now
                    </a>
                @endif
            </div>
        </div>
    </div>
</div>
