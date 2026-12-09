<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use App\Enums\DocumentType;
use App\Enums\ProgramCategory;
use App\Enums\ProgramStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class SponsorshipProgram extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sponsor_id',
        'program_name',
        'category',
        'total_slots',
        'available_slots',
        'status',
        'min_gpa',
        'target_course',
        'address_requirement',
        'target_province',
        'target_municipality',
        'requires_relative_verification',
        'eligible_year_levels',
        'eligible_campuses',
        'required_documents',
        'end_date',
        'application_deadline',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ProgramCategory::class,
            'total_slots' => 'integer',
            'status' => ProgramStatus::class,
            'available_slots' => 'integer',
            'min_gpa' => 'decimal:2',
            'requires_relative_verification' => 'boolean',
            'eligible_year_levels' => 'array',
            'eligible_campuses' => 'array',
            'required_documents' => 'array',
            'end_date' => 'date',
            'application_deadline' => 'date',
        ];
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Sponsor::class);
    }

    public function academicPrograms(): BelongsToMany
    {
        return $this->belongsToMany(
            AcademicProgram::class,
            'program_academic_program',
            'sponsorship_program_id',
            'academic_program_id'
        )->withTimestamps();
    }

    public function courses(): BelongsToMany
    {
        return $this->academicPrograms();
    }

    /**
     * @return Collection<int, string>
     */
    public function getEligibleCoursesAttribute(): Collection
    {
        $programs = $this->relationLoaded('courses')
            ? $this->courses
            : ($this->relationLoaded('academicPrograms') ? $this->academicPrograms : $this->academicPrograms);

        if ($programs && $programs->isNotEmpty()) {
            return $programs->map(fn ($p) => $p->name ?: $p->code)->values();
        }

        if (filled($this->target_course)) {
            return collect(explode(',', (string) $this->target_course))
                ->map(fn ($c) => trim($c))
                ->filter()
                ->values();
        }

        return collect();
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function getFilledSlotsAttribute(): int
    {
        if (array_key_exists('approved_count', $this->attributes)) {
            return max(0, (int) $this->attributes['approved_count']);
        }

        $query = $this->applications();

        if ($this->status === ProgramStatus::Open) {
            // Only Approved applications consume program capacity. Pending,
            // Verified, Rejected, and Ongoing applications never reduce the
            // remaining slot quota.
            $query->where('status', ApplicationStatus::Approved);
        } else {
            $query->previouslyApprovedBeneficiaries();
        }

        return (int) $query
            ->distinct('student_profile_id')
            ->count('student_profile_id');
    }

    public function getAvailableSlotsAttribute(): int
    {
        return max(0, (int) $this->total_slots - $this->filled_slots);
    }

    public function getUtilizationAttribute(): int
    {
        return $this->total_slots > 0
            ? (int) round(($this->filled_slots / (int) $this->total_slots) * 100)
            : 0;
    }

    public function blockingApplicationForStudent(int $studentProfileId): ?Application
    {
        return $this->applications()
            ->where('student_profile_id', $studentProfileId)
            ->whereIn('status', [
                ApplicationStatus::Pending,
                ApplicationStatus::Verified,
                ApplicationStatus::Approved,
                ApplicationStatus::Ongoing,
                ApplicationStatus::ResubmissionRequested,
            ])
            ->latest()
            ->first();
    }

    public function hasActiveApplicationForStudent(int $studentProfileId): bool
    {
        return $this->blockingApplicationForStudent($studentProfileId) !== null;
    }

    public function hasRejectedApplicationForStudent(int $studentProfileId): bool
    {
        return $this->applications()
            ->where('student_profile_id', $studentProfileId)
            ->where(function ($query): void {
                $query->where('status', ApplicationStatus::Rejected)
                    ->orWhere('status', 'rejected')
                    ->orWhere('status', 'REJECTED');
            })
            ->exists();
    }

    public function cascadeExpiredApplications(): void
    {
        $applicationIds = $this->applications()
            ->whereIn('status', [
                ApplicationStatus::Approved,
                ApplicationStatus::Verified,
                ApplicationStatus::Pending,
                ApplicationStatus::Ongoing,
                ApplicationStatus::ResubmissionRequested,
            ])
            ->pluck('id');

        if ($applicationIds->isEmpty()) {
            return;
        }

        $this->applications()
            ->whereKey($applicationIds)
            ->update(['status' => ApplicationStatus::Expired->value]);

        StudentProfile::query()
            ->whereIn('active_sponsorship_id', $applicationIds)
            ->update(['active_sponsorship_id' => null]);
    }

    public function fixedLists(): HasMany
    {
        return $this->hasMany(FixedList::class);
    }

    public function generatedBatches(): HasMany
    {
        return $this->hasMany(GeneratedBatch::class);
    }

    public function sponsorApprovals(): HasMany
    {
        return $this->hasMany(SponsorApproval::class);
    }

    /**
     * Canonical required-document values for this program, derived from the
     * required_documents checklist (label → document types). Falls back to the
     * application-level required set when no checklist is configured.
     *
     * @return list<string>
     */
    public function requiredDocumentCanonicalValues(): array
    {
        $required = [];

        foreach ((array) $this->required_documents ?? [] as $label) {
            foreach (DocumentType::typesForLabel((string) $label) as $type) {
                $required[] = DocumentType::canonicalValue($type);
            }
        }

        if ($required === []) {
            foreach (DocumentType::requiredForApplication() as $type) {
                $required[] = DocumentType::canonicalValue($type);
            }
        }

        return array_values(array_unique($required));
    }

    public function requiresBeneficiaryRelationshipEvidence(): bool
    {
        return $this->category === ProgramCategory::EmployeeBased || $this->requires_relative_verification;
    }

    /** Explicit program requirements for beneficiary processing, without intake defaults. */
    public function beneficiaryRequiredDocumentTypes(): array
    {
        $required = [];
        foreach ((array) $this->required_documents as $label) {
            foreach (DocumentType::typesForLabel((string) $label) as $type) {
                $required[] = DocumentType::canonicalValue($type);
            }
        }
        if ($this->requiresBeneficiaryRelationshipEvidence()) {
            $required[] = DocumentType::EmployeeProofOfKinship->value;
        }

        return array_values(array_unique($required));
    }

    public function beneficiaryQualificationRequirements(): array
    {
        $documents = $this->beneficiaryRequiredDocumentTypes();
        $location = strtolower((string) $this->address_requirement);

        return [
            'gpa_submitted' => $this->min_gpa !== null || in_array(DocumentType::CertificateOfGrades->value, $documents, true),
            'address_submitted' => filled($location) || filled($this->target_province) || filled($this->target_municipality)
                || in_array(DocumentType::ProofOfResidence->value, $documents, true),
            'is_rural_submitted' => str_contains($location, 'rural') || str_contains($location, 'urban'),
        ];
    }

    /** Reusable for submission/approval/forwarding; a full program can still be forwarded. */
    public function beneficiaryEligibilityErrors(Application $application): array
    {
        $errors = [];
        $profile = $application->studentProfile;
        if ($profile === null || (int) $application->sponsorship_program_id !== (int) $this->id) {
            return ['The beneficiary must belong to this program and a valid student profile.'];
        }
        if (! $profile->hasDocumentedSleFheVerification()) {
            $errors[] = 'Documented FASSG SLE-FHE verification is required.';
        }
        if ($this->status === ProgramStatus::Expired || ($this->end_date !== null && $this->end_date->toDateString() < now()->toDateString())) {
            $errors[] = 'The sponsorship program has expired.';
        }
        foreach ($this->beneficiaryQualificationRequirements() as $field => $mandatory) {
            if ($mandatory && ($application->{$field} === null || $application->{$field} === '')) {
                $errors[] = "Record and verify the required {$field}.";
            }
        }
        if ($application->gpa_submitted !== null && ((float) $application->gpa_submitted <= 0
            || (float) $application->gpa_submitted > 5
            || ($this->min_gpa !== null && (float) $application->gpa_submitted > (float) $this->min_gpa))) {
            $errors[] = 'Recorded GWA does not satisfy the program requirement.';
        }
        if (! $this->courseIsEligibleFor($profile)) {
            $errors[] = 'The student academic program is not eligible.';
        }
        if (! empty($this->eligible_year_levels) && ($profile->year_level === null
            || ! in_array((string) $profile->year_level, array_map('strval', $this->eligible_year_levels), true))) {
            $errors[] = 'The student year level is not eligible.';
        }
        if (! empty($this->eligible_campuses) && ! in_array($profile->campus, (array) $this->eligible_campuses, true)) {
            $errors[] = 'The student campus is not eligible.';
        }
        $location = strtolower((string) $this->address_requirement);
        if ((str_contains($location, 'rural') && $application->is_rural_submitted !== true)
            || (str_contains($location, 'urban') && $application->is_rural_submitted !== false)) {
            $errors[] = 'Verified rurality does not satisfy the program requirement.';
        }
        if (str_contains($location, 'davao oriental')
            && ! str_contains(strtolower((string) $application->address_submitted), 'davao oriental')) {
            $errors[] = 'Verified address does not satisfy the program requirement.';
        }
        // Use the recorded verified address, never an unverified request fallback.
        $verifiedAddress = strtolower((string) $profile->sleFheVerification?->verified_address);
        foreach (['target_province', 'target_municipality'] as $field) {
            if (filled($this->{$field}) && ! str_contains($verifiedAddress, strtolower(trim($this->{$field})))) {
                $errors[] = 'Documented residential location does not satisfy the program requirement.';
            }
        }
        foreach ((array) $this->required_documents as $label) {
            if (DocumentType::typesForLabel((string) $label) === []) {
                $errors[] = 'A configured document requirement is unrecognized and needs FASSG review.';
            }
        }
        $documentTypes = $application->documents->filter(fn ($document) =>
            \Illuminate\Support\Facades\Storage::disk('local')->exists($document->file_path))
            ->map(fn ($document) => DocumentType::canonicalValue($document->document_type))->all();
        if (array_diff($this->beneficiaryRequiredDocumentTypes(), $documentTypes) !== []) {
            $errors[] = 'Required supporting documents are missing.';
        }
        if ($this->requiresBeneficiaryRelationshipEvidence() && (blank($application->employee_name)
            || blank($application->employee_id_number) || blank($application->employee_relationship))) {
            $errors[] = 'Verified employee relationship details are required.';
        }

        return $errors;
    }

    public function isOpen(): bool
    {
        return $this->status === ProgramStatus::Open;
    }

    public function isApplicationClosed(): bool
    {
        return $this->application_deadline && now()->gt($this->application_deadline->endOfDay());
    }

    public function decrementAvailableSlot(): bool
    {
        // Use the raw DB column for the guard — the dynamic accessor already
        // reflects the just-saved Ongoing application, so checking it here
        // would give a false "no slots" result.
        $rawAvailable = (int) $this->attributes['available_slots'];

        if ($rawAvailable <= 0) {
            return false;
        }

        $this->decrement('available_slots');
        $this->refresh();

        // After decrement, check if either the DB column or live accessor reached 0 or less.
        if ((int) $this->getRawOriginal('available_slots') <= 0 || $this->available_slots <= 0) {
            $this->update(['status' => ProgramStatus::Closed]);
        }

        return true;
    }

    public function getEffectiveStatusAttribute(): ProgramStatus
    {
        $status = $this->getRawOriginal('status');

        if (
            $status === ProgramStatus::Expired->value
            || ($this->end_date !== null && Carbon::parse($this->end_date)->endOfDay()->isPast())
        ) {
            return ProgramStatus::Expired;
        }

        if ($status === ProgramStatus::Closed->value || $this->available_slots <= 0) {
            return ProgramStatus::Closed;
        }

        return ProgramStatus::tryFrom((string) $status) ?? ProgramStatus::Open;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', ProgramStatus::Open);
    }

    /**
     * Check a student profile against this program's course, year level,
     * campus, and address/residency requirements without any submitted data.
     *
     * @return array{is_eligible: bool, reasons: list<string>}
     */
    public function checkEligibility(StudentProfile $profile, bool $includeAvailability = true): array
    {
        $reasons = [];

        if ($includeAvailability) {
            if (! $this->isOpen()) {
                $reasons[] = 'This sponsorship program is not open for applications.';
            }

            if ($this->available_slots < 1) {
                $reasons[] = 'This sponsorship program has no remaining slots.';
            }
        }

        if (! $this->courseIsEligibleFor($profile)) {
            $reasons[] = 'Your course is not eligible for this program.';
        }

        if (! empty($this->eligible_year_levels) && $profile->year_level !== null) {
            $allowedLevels = array_map('strval', $this->eligible_year_levels);

            if (! in_array((string) $profile->year_level, $allowedLevels, true)) {
                $formatted = implode(', ', array_map(fn ($y) => "Year {$y}", $allowedLevels));
                $reasons[] = "This program is only open to: {$formatted}. Your year level does not qualify.";
            }
        }

        $eligibleCampuses = (array) ($this->eligible_campuses ?? []);

        if ($eligibleCampuses !== [] && filled($profile->campus) && ! in_array($profile->campus, $eligibleCampuses, true)) {
            $reasons[] = 'Your registered campus ('.($profile->campus ?? 'Not Assigned').') is not eligible for this sponsorship program.';
        }

        if (filled($this->address_requirement)) {
            $requirement = strtolower((string) $this->address_requirement);

            $location = strtolower(trim((string) $profile->sleFheVerification?->verified_address));

            if (str_contains($requirement, 'davao oriental') && ! str_contains($location, 'davao oriental')) {
                $reasons[] = 'Your address does not meet the program location requirement.';
            }

            if ((str_contains($requirement, 'rural') || str_contains($requirement, 'urban')) && $location === '') {
                $reasons[] = 'Provide your residential address to verify the program location requirement.';
            }
        }

        [$studentProvince, $studentMunicipality] = $this->studentLocationComponents($profile);

        if (filled($this->target_province)
            && strcasecmp(trim($studentProvince), trim((string) $this->target_province)) !== 0) {
            $reasons[] = "This program is limited to applicants residing in {$this->target_province}.";
        }

        if (filled($this->target_municipality)
            && strcasecmp(trim($studentMunicipality), trim((string) $this->target_municipality)) !== 0) {
            $reasons[] = "This program is limited to applicants residing in {$this->target_municipality}.";
        }

        return [
            'is_eligible' => $reasons === [],
            'reasons' => $reasons,
        ];
    }

    /**
     * Assess verified profile requirements without treating information that
     * belongs in the application form as a confirmed eligibility failure.
     * Program availability is reported separately by the opportunities page.
     *
     * @return array{status: 'eligible'|'ineligible'|'evidence_required', reasons: list<string>, profile_evidence: list<string>, application_evidence: list<string>, can_continue: bool, is_eligible: bool}
     */
    public function assessStudentEligibility(StudentProfile $profile, bool $sleFheVerified): array
    {
        if (! $sleFheVerified) {
            return [
                'status' => 'evidence_required',
                'reasons' => ['Complete SLE-FHE verification before applying.'],
                'profile_evidence' => ['Complete SLE-FHE verification before applying.'],
                'application_evidence' => [],
                'can_continue' => false,
                'is_eligible' => false,
            ];
        }

        $profileEvidence = [];
        $profileEvidenceReasons = [];
        $hasCourseRestriction = $this->academicPrograms->isNotEmpty() || filled($this->target_course);

        if ($hasCourseRestriction && blank($profile->academic_program_id) && blank($profile->course)) {
            $profileEvidence[] = 'Your academic program is missing from the verified profile.';
            $profileEvidenceReasons[] = 'Your course is not eligible for this program.';
        }

        if (! empty($this->eligible_year_levels) && $profile->year_level === null) {
            $profileEvidence[] = 'Your year level is missing from the verified profile.';
        }

        $eligibleCampuses = (array) ($this->eligible_campuses ?? []);
        if ($eligibleCampuses !== [] && blank($profile->campus)) {
            $profileEvidence[] = 'Your campus is missing from the verified profile.';
            $profileEvidenceReasons[] = 'Your registered campus (Not Assigned) is not eligible for this sponsorship program.';
        }

        $verifiedAddress = trim((string) $profile->sleFheVerification?->verified_address);
        $hasLocationRestriction = filled($this->address_requirement)
            || filled($this->target_province)
            || filled($this->target_municipality);
        [$studentProvince, $studentMunicipality] = $this->studentLocationComponents($profile);

        if ($hasLocationRestriction && $verifiedAddress === '') {
            $profileEvidence[] = 'Your verified residential address is missing from the SLE-FHE profile.';
            $profileEvidenceReasons[] = 'Your address does not meet the program location requirement.';
            $profileEvidenceReasons[] = 'Provide your residential address to verify the program location requirement.';
            $profileEvidenceReasons[] = 'This program is limited to applicants residing in '.$this->target_province.'.';
            $profileEvidenceReasons[] = 'This program is limited to applicants residing in '.$this->target_municipality.'.';
        } elseif (filled($this->target_province) && blank($studentProvince)) {
            $profileEvidence[] = 'The province in your verified address could not be confirmed. Ask FASSG to review your profile.';
            $profileEvidenceReasons[] = 'This program is limited to applicants residing in '.$this->target_province.'.';
        } elseif (filled($this->target_municipality) && blank($studentMunicipality)) {
            $profileEvidence[] = 'The municipality in your verified address could not be confirmed. Ask FASSG to review your profile.';
            $profileEvidenceReasons[] = 'This program is limited to applicants residing in '.$this->target_municipality.'.';
        }

        if (! $profile->hasCompleteIdentity()) {
            $profileEvidence[] = 'Your student ID, academic program, or year level is missing from the verified profile.';
        }

        $assessment = $this->checkEligibility($profile, includeAvailability: false);
        $reasons = array_values(array_filter(
            $assessment['reasons'],
            static fn (string $reason): bool => ! in_array($reason, $profileEvidenceReasons, true),
        ));

        $applicationEvidence = [];
        if ($this->min_gpa !== null) {
            $applicationEvidence[] = 'Enter your current GPA in the application form; it will be checked against the program requirement.';
        }
        $requiredDocuments = array_values(array_filter((array) ($this->required_documents ?? []), 'filled'));
        if ($requiredDocuments !== []) {
            $applicationEvidence[] = 'Upload the required documents: '.implode(', ', $requiredDocuments).'.';
        }
        if ($this->requiresBeneficiaryRelationshipEvidence()) {
            $applicationEvidence[] = 'Provide the required employee relationship details and supporting evidence in the application form.';
        }
        $addressRequirement = strtolower((string) $this->address_requirement);
        if (str_contains($addressRequirement, 'rural') || str_contains($addressRequirement, 'urban')) {
            $applicationEvidence[] = 'Select your residential area type in the application form; FASSG will review the supporting evidence.';
        }

        if ($reasons !== []) {
            $status = 'ineligible';
        } elseif ($profileEvidence !== [] || $applicationEvidence !== []) {
            $status = 'evidence_required';
        } else {
            $status = 'eligible';
        }

        return [
            'status' => $status,
            'reasons' => $reasons,
            'profile_evidence' => array_values(array_unique($profileEvidence)),
            'application_evidence' => $applicationEvidence,
            'can_continue' => $reasons === [] && $profileEvidence === [],
            'is_eligible' => $reasons === [] && $profileEvidence === [],
        ];
    }

    /**
     * Resolve the student's structured province and municipality from their
     * SLE-FHE residential address, falling back to parsing the free-text
     * verified address when no structured request exists.
     *
     * @return array{0: string, 1: string}
     */
    private function studentLocationComponents(StudentProfile $profile): array
    {
        $requestedAddress = $profile->sleFheRequest;

        if ($requestedAddress !== null && $requestedAddress->status === 'verified') {
            return [
                (string) $requestedAddress->province,
                (string) $requestedAddress->municipality_city,
            ];
        }

        $parts = array_values(array_filter(
            array_map('trim', explode(',', (string) ($profile->sleFheVerification?->verified_address ?? ''))),
            static fn (string $part): bool => $part !== '',
        ));

        return [$parts[3] ?? '', $parts[2] ?? ''];
    }

    /**
     * Whether the student's course / degree program qualifies for this program.
     */
    private function courseIsEligibleFor(StudentProfile $profile): bool
    {
        $academicPrograms = $this->academicPrograms;

        if ($academicPrograms->isNotEmpty()) {
            if ($profile->academic_program_id !== null && $academicPrograms->contains('program_id', $profile->academic_program_id)) {
                return true;
            }

            $studentCourse = trim((string) $profile->course);

            foreach ($academicPrograms as $academicProgram) {
                if (strcasecmp(trim($academicProgram->code), $studentCourse) === 0 || strcasecmp(trim($academicProgram->name), $studentCourse) === 0) {
                    return true;
                }
            }

            return false;
        }

        if (! filled($this->target_course)) {
            return true;
        }

        $allowedCourses = array_map('trim', explode(',', (string) $this->target_course));

        return in_array(trim((string) $profile->course), $allowedCourses, true);
    }

    /**
     * GWA uses the Philippine scale (1.00 is highest). A lower submitted GWA is better.
     *
     * @return list<string>
     */
    public function eligibilityErrors(
        StudentProfile $profile,
        float $gpa,
        string $address,
        bool $isRural,
        bool $enforceMinimumGwa = true,
    ): array {
        $errors = [];

        if (! $this->isOpen()) {
            $errors[] = 'This sponsorship program is not open for applications.';
        }

        if ($this->available_slots < 1) {
            $errors[] = 'This sponsorship program has no remaining slots.';
        }

        if ($enforceMinimumGwa && $this->min_gpa !== null && $gpa > (float) $this->min_gpa) {
            $errors[] = "Submitted GWA must be {$this->min_gpa} or better.";
        }

        if (! $this->courseIsEligibleFor($profile)) {
            $errors[] = 'Your course is not eligible for this program.';
        }

        if (filled($this->address_requirement)) {
            $requirement = strtolower((string) $this->address_requirement);

            if (str_contains($requirement, 'rural') && ! $isRural) {
                $errors[] = 'This program requires rural residency.';
            }

            if (str_contains($requirement, 'urban') && $isRural) {
                $errors[] = 'This program requires urban residency.';
            }

            $location = strtolower(trim($address));

            if (str_contains($requirement, 'davao oriental') && ! str_contains($location, 'davao oriental')) {
                $errors[] = 'Your address does not meet the program location requirement.';
            }
        }

        [$studentProvince, $studentMunicipality] = $this->studentLocationComponents($profile);

        if (filled($this->target_province)
            && strcasecmp(trim($studentProvince), trim((string) $this->target_province)) !== 0) {
            $errors[] = "This program is limited to applicants residing in {$this->target_province}.";
        }

        if (filled($this->target_municipality)
            && strcasecmp(trim($studentMunicipality), trim((string) $this->target_municipality)) !== 0) {
            $errors[] = "This program is limited to applicants residing in {$this->target_municipality}.";
        }

        if (! empty($this->eligible_year_levels) && $profile->year_level !== null) {
            $allowedLevels = array_map('strval', $this->eligible_year_levels);
            if (! in_array((string) $profile->year_level, $allowedLevels, true)) {
                $formatted = implode(', ', array_map(fn ($y) => "Year {$y}", $allowedLevels));
                $errors[] = "This program is only open to: {$formatted}. Your year level does not qualify.";
            }
        }

        return $errors;
    }
}
