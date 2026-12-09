<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class AcademicProgram extends Model
{
    use HasFactory;

    protected $table = 'academic_programs';

    protected $primaryKey = 'program_id';

    protected $hidden = ['normalized_code'];

    protected $fillable = [
        'program_id',
        'code',
        'name',
        'short_name',
        'is_board_program',
        'is_undergraduate',
        'is_active',
    ];

    protected $casts = [
        'is_board_program' => 'boolean',
        'is_undergraduate' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $program): void {
            $normalizedCode = mb_strtolower(trim((string) $program->code));
            if ($normalizedCode === '') {
                throw ValidationException::withMessages(['code' => 'An academic program code is required.']);
            }

            $duplicate = static::query()
                ->whereRaw('LOWER(TRIM(code)) = ?', [$normalizedCode])
                ->when($program->exists, fn (Builder $query) => $query->whereKeyNot($program->getKey()))
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages(['code' => 'This academic program code is already in use.']);
            }
        });
    }

    /**
     * Return one display option for exact duplicate catalog rows, retaining the
     * lowest ID only when every user-visible and eligibility attribute matches.
     * This does not change or remap any stored student or sponsorship reference.
     */
    public function scopeCanonicalOption(Builder $query): Builder
    {
        return $query->whereNotExists(function ($duplicates): void {
            $duplicates->selectRaw('1')
                ->from('academic_programs as duplicate_programs')
                ->whereColumn('duplicate_programs.program_id', '<', 'academic_programs.program_id')
                ->whereRaw('LOWER(TRIM(duplicate_programs.code)) = LOWER(TRIM(academic_programs.code))')
                ->whereRaw('LOWER(TRIM(duplicate_programs.name)) = LOWER(TRIM(academic_programs.name))')
                ->where(function ($sameShortName): void {
                    $sameShortName->whereColumn('duplicate_programs.short_name', 'academic_programs.short_name')
                        ->orWhere(function ($bothNull): void {
                            $bothNull->whereNull('duplicate_programs.short_name')
                                ->whereNull('academic_programs.short_name');
                        });
                })
                ->whereColumn('duplicate_programs.is_board_program', 'academic_programs.is_board_program')
                ->whereColumn('duplicate_programs.is_undergraduate', 'academic_programs.is_undergraduate')
                ->whereColumn('duplicate_programs.is_active', 'academic_programs.is_active');
        });
    }

    public function studentProfiles(): HasMany
    {
        return $this->hasMany(StudentProfile::class, 'academic_program_id', 'program_id');
    }

    public function scholarshipPrograms(): BelongsToMany
    {
        return $this->belongsToMany(
            SponsorshipProgram::class,
            'program_academic_program',
            'academic_program_id',
            'sponsorship_program_id'
        )->withTimestamps();
    }
}
