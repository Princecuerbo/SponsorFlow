<?php

namespace App\Models;

use App\Enums\SleFheStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentProfile extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'student_id_number',
        'first_name',
        'middle_name',
        'last_name',
        'extension_name',
        'course',
        'academic_program_id',
        'campus',
        'contact_number',
        'year_level',
        'gender',
        'birthdate',
        'active_sponsorship_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'year_level' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getFullNameAttribute(): string
    {
        $parts = array_filter([
            $this->first_name,
            $this->middle_name,
            $this->last_name,
            $this->extension_name,
        ]);

        $name = trim(implode(' ', $parts));

        return $name !== '' ? $name : (string) ($this->user?->name ?? '');
    }

    public function getFullAddressAttribute(): string
    {
        return $this->sleFheVerification?->verified_address
            ?? $this->sleFheRequest?->full_address
            ?? '';
    }

    public function getDisplayCourseAttribute(): string
    {
        return $this->academicProgram?->name ?? $this->course ?? 'Unspecified';
    }

    public function academicProgram(): BelongsTo
    {
        return $this->belongsTo(AcademicProgram::class, 'academic_program_id', 'program_id');
    }

    public function program(): BelongsTo
    {
        return $this->academicProgram();
    }

    public function activeSponsorship(): BelongsTo
    {
        return $this->belongsTo(Application::class, 'active_sponsorship_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function sleFheRequest(): HasOne
    {
        return $this->hasOne(SleFheRequest::class)->latestOfMany();
    }

    public function sleFheRequests(): HasMany
    {
        return $this->hasMany(SleFheRequest::class, 'student_profile_id');
    }

    public function sleFheVerification(): HasOne
    {
        return $this->hasOne(SleFheVerification::class);
    }

    public function sleFheRejections(): HasMany
    {
        return $this->hasMany(SleFheRejection::class);
    }

    public function getSleFheStatusAttribute(): string
    {
        if ($this->hasDocumentedSleFheVerification()) {
            return SleFheStatus::Verified->value;
        }

        if ($this->sleFheRequest()->where('status', 'pending')->exists()) {
            return SleFheStatus::PendingReview->value;
        }

        if ($this->sleFheRejections()->exists()) {
            return SleFheStatus::Rejected->value;
        }

        return SleFheStatus::Unverified->value;
    }

    /**
     * All approved/ongoing applications that currently count as an active
     * sponsorship under the same rule used by hasActiveSponsorship().
     *
     * The recorded pointer is preferred when valid; any additional qualifying
     * applications are still returned so callers can surface the anomaly
     * instead of silently discarding records.
     *
     * @return \Illuminate\Support\Collection<int, Application>
     */
    public function activeSponsorshipApplications(): \Illuminate\Support\Collection
    {
        $applications = collect();

        $pointer = $this->activeSponsorship;
        if (
            $pointer !== null
            && (int) $pointer->student_profile_id === (int) $this->id
            && $pointer->isActiveSponsorship()
            && $this->isProgramActive($pointer->sponsorshipProgram)
        ) {
            $applications->push($pointer);
        }

        $this->applications()
            ->with('sponsorshipProgram')
            ->approvedBeneficiaries()
            ->whereHas('sponsorshipProgram', function ($query) {
                $query->where('status', '!=', 'Expired')
                    ->where(function ($q) {
                        $q->whereNull('end_date')
                            ->orWhere('end_date', '>=', now()->toDateString());
                    });
            })
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->get()
            ->each(function (Application $application) use ($applications): void {
                if (! $applications->contains(
                    fn (Application $existing): bool => (int) $existing->id === (int) $application->id,
                )) {
                    $applications->push($application);
                }
            });

        return $applications;
    }

    public function activeSponsorshipApplication(): ?Application
    {
        return $this->activeSponsorshipApplications()->first();
    }

    public function hasActiveSponsorship(): bool
    {
        return $this->activeSponsorshipApplications()->isNotEmpty();
    }

    /**
     * Check if a program is still active (not expired and end_date hasn't passed)
     */
    private function isProgramActive(?SponsorshipProgram $program): bool
    {
        if ($program === null) {
            return false;
        }

        // Program must not be expired
        if ($program->status?->value === 'Expired') {
            return false;
        }

        // If end_date exists, it must be in the future or today
        if ($program->end_date !== null && $program->end_date < now()->toDateString()) {
            return false;
        }

        return true;
    }

    public function hasCompleteIdentity(): bool
    {
        return filled($this->student_id_number)
            && (filled($this->academic_program_id) || filled($this->course))
            && $this->year_level !== null;
    }

    public function hasDocumentedSleFheVerification(): bool
    {
        return $this->sleFheVerification()->whereNotNull('verified_by')->whereNotNull('verified_at')->exists();
    }

    /** Inspection only: never repair an active pointer or infer verification. */
    public function hasConflictingActiveSponsorship(?int $exceptApplicationId = null, bool $lock = false): bool
    {
        $active = $this->activeSponsorship()->first();
        if ($active !== null && (int) $active->student_profile_id !== (int) $this->id) {
            return true;
        }

        $query = $this->applications()->approvedBeneficiaries()
            ->when($exceptApplicationId !== null, fn ($query) => $query->whereKeyNot($exceptApplicationId))
            ->whereHas('sponsorshipProgram', fn ($query) => $query->where('status', '!=', 'Expired')
                ->where(fn ($dates) => $dates->whereNull('end_date')->orWhere('end_date', '>=', now()->toDateString())));

        return $lock ? $query->orderBy('id')->lockForUpdate()->get(['applications.id'])->isNotEmpty() : $query->exists();
    }

    /** Compatibility inspection only. A fixed-list match is never verification evidence. */
    public function syncSleFheFromFixedLists(): bool
    {
        return $this->hasDocumentedSleFheVerification();
    }

    public function scopeSleFheVerified(Builder $query): Builder
    {
        return $query->whereHas('sleFheVerification', fn (Builder $verification) =>
            $verification->whereNotNull('verified_by')->whereNotNull('verified_at'));
    }

    public function isSleFheVerified(): bool
    {
        return $this->hasDocumentedSleFheVerification();
    }
}
