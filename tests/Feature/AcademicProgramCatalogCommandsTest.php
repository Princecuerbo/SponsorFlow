<?php

namespace Tests\Feature;

use App\Models\AcademicProgram;
use App\Models\SponsorshipProgram;
use App\Models\StudentProfile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademicProgramCatalogCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bsed_filipino_provisioning_is_explicit_and_idempotent(): void
    {
        $this->artisan('academic-programs:provision-bsed-filipino')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('academic_programs', ['code' => 'BSEd-Fil']);

        $this->artisan('academic-programs:provision-bsed-filipino', ['--apply' => true])
            ->expectsConfirmation('Add the reviewed BSEd-Fil program without changing other catalog rows?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('academic_programs', [
            'code' => 'BSEd-Fil',
            'name' => 'Bachelor of Secondary Education major in Filipino',
        ]);

        $this->artisan('academic-programs:provision-bsed-filipino', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame(1, AcademicProgram::query()->whereRaw('LOWER(TRIM(code)) = ?', ['bsed-fil'])->count());
    }

    public function test_database_constraint_rejects_case_and_whitespace_variant_program_codes(): void
    {
        AcademicProgram::factory()->create(['code' => 'BSIT']);

        try {
            AcademicProgram::factory()->create(['code' => ' bsit ']);
            $this->fail('Model validation should reject a normalized duplicate code.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
        }

        try {
            \Illuminate\Support\Facades\DB::table('academic_programs')->insert([
                'code' => ' bsit ', 'name' => 'Duplicate bypass attempt', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('The database constraint should reject a normalized duplicate code.');
        } catch (QueryException) {
            $this->assertSame(1, AcademicProgram::query()->whereRaw('LOWER(TRIM(code)) = ?', ['bsit'])->count());
        }
    }

    public function test_bsit_consolidation_plan_deduplicates_options_and_preserves_references(): void
    {
        Schema::table('academic_programs', function (Blueprint $table): void {
            $table->dropUnique('academic_programs_normalized_code_unique');
            $table->dropColumn('normalized_code');
        });

        $now = now();
        foreach ([12, 33, 34] as $programId) {
            DB::table('academic_programs')->insert([
                'program_id' => $programId,
                'code' => 'BSIT',
                'name' => 'Bachelor of Science in Information Technology',
                'short_name' => 'BSIT',
                'is_board_program' => false,
                'is_undergraduate' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->assertSame([12], AcademicProgram::query()->canonicalOption()->pluck('program_id')->all());

        $profileA = StudentProfile::factory()->create(['academic_program_id' => 33]);
        $profileB = StudentProfile::factory()->create(['academic_program_id' => 34]);
        $sponsorshipA = SponsorshipProgram::factory()->create();
        $sponsorshipB = SponsorshipProgram::factory()->create();

        DB::table('program_academic_program')->insert([
            ['academic_program_id' => 12, 'sponsorship_program_id' => $sponsorshipA->id, 'created_at' => $now, 'updated_at' => $now],
            ['academic_program_id' => 33, 'sponsorship_program_id' => $sponsorshipA->id, 'created_at' => $now, 'updated_at' => $now],
            ['academic_program_id' => 34, 'sponsorship_program_id' => $sponsorshipB->id, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->artisan('academic-programs:consolidate-bsit')
            ->assertExitCode(0);
        $this->assertDatabaseHas('academic_programs', ['program_id' => 33]);

        $this->artisan('academic-programs:consolidate-bsit', ['--apply' => true])
            ->expectsConfirmation('Move all references to program_id 12 and remove only duplicate rows 33 and 34?', 'yes')
            ->assertExitCode(0);

        $this->assertSame(12, (int) $profileA->fresh()->academic_program_id);
        $this->assertSame(12, (int) $profileB->fresh()->academic_program_id);
        $this->assertDatabaseMissing('academic_programs', ['program_id' => 33]);
        $this->assertDatabaseMissing('academic_programs', ['program_id' => 34]);
        $this->assertDatabaseHas('program_academic_program', [
            'academic_program_id' => 12,
            'sponsorship_program_id' => $sponsorshipA->id,
        ]);
        $this->assertDatabaseHas('program_academic_program', [
            'academic_program_id' => 12,
            'sponsorship_program_id' => $sponsorshipB->id,
        ]);
        $this->assertSame(2, DB::table('program_academic_program')->where('academic_program_id', 12)->count());
    }
}
