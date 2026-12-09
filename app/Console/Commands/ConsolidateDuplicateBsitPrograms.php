<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ConsolidateDuplicateBsitPrograms extends Command
{
    protected $signature = 'academic-programs:consolidate-bsit {--apply : Apply the verified reference-preserving consolidation}';

    protected $description = 'Plan or consolidate identical duplicate BSIT catalog rows, retaining program ID 12';

    private const CANONICAL_ID = 12;

    /** @var list<int> */
    private const DUPLICATE_IDS = [33, 34];

    public function handle(): int
    {
        try {
            $plan = $this->buildPlan();
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Canonical record: program_id 12 (BSIT).');
        $this->line('Duplicate records found: '.($plan['duplicate_ids'] === [] ? 'none; already consolidated' : implode(', ', $plan['duplicate_ids']).'.'));
        $this->line('Student profile assignments to move: '.$plan['student_reference_count']);
        $this->line('Distinct sponsorship eligibility mappings to preserve: '.$plan['sponsorship_mapping_count']);

        if (! $this->option('apply')) {
            $this->warn('Dry run only. No database changes were made. Use --apply after reviewing this plan and approving the data change.');

            return self::SUCCESS;
        }

        if ($this->input->isInteractive()
            && ! $this->confirm('Move all references to program_id 12 and remove only duplicate rows 33 and 34?')) {
            $this->info('Cancelled. No database changes were made.');

            return self::SUCCESS;
        }

        try {
            $result = DB::transaction(function (): array {
                // Revalidate under transaction immediately before any mutation.
                $plan = $this->buildPlan(lock: true);
                $duplicateIds = $plan['duplicate_ids'];

                if ($duplicateIds === []) {
                    return ['profiles' => 0, 'mappings' => 0, 'deleted' => 0];
                }

                $mappings = DB::table('program_academic_program')
                    ->whereIn('academic_program_id', $duplicateIds)
                    ->get(['sponsorship_program_id', 'created_at', 'updated_at']);
                $sponsorshipIds = $mappings->pluck('sponsorship_program_id')->unique()->values();

                foreach ($mappings as $mapping) {
                    $exists = DB::table('program_academic_program')
                        ->where('academic_program_id', self::CANONICAL_ID)
                        ->where('sponsorship_program_id', $mapping->sponsorship_program_id)
                        ->exists();

                    if (! $exists) {
                        DB::table('program_academic_program')->insert([
                            'academic_program_id' => self::CANONICAL_ID,
                            'sponsorship_program_id' => $mapping->sponsorship_program_id,
                            'created_at' => $mapping->created_at,
                            'updated_at' => $mapping->updated_at,
                        ]);
                    }
                }

                $profileCount = DB::table('student_profiles')
                    ->whereIn('academic_program_id', $duplicateIds)
                    ->update(['academic_program_id' => self::CANONICAL_ID]);

                DB::table('program_academic_program')
                    ->whereIn('academic_program_id', $duplicateIds)
                    ->delete();

                $remainingStudentRefs = DB::table('student_profiles')
                    ->whereIn('academic_program_id', $duplicateIds)->count();
                $remainingEligibilityRefs = DB::table('program_academic_program')
                    ->whereIn('academic_program_id', $duplicateIds)->count();
                $missingMappings = $sponsorshipIds->filter(fn ($sponsorshipId) => ! DB::table('program_academic_program')
                    ->where('academic_program_id', self::CANONICAL_ID)
                    ->where('sponsorship_program_id', $sponsorshipId)->exists());

                if ($remainingStudentRefs !== 0 || $remainingEligibilityRefs !== 0 || $missingMappings->isNotEmpty()) {
                    throw new RuntimeException('Reference preservation check failed; the transaction was rolled back.');
                }

                $deleted = DB::table('academic_programs')->whereIn('program_id', $duplicateIds)->delete();

                return ['profiles' => $profileCount, 'mappings' => $sponsorshipIds->count(), 'deleted' => $deleted];
            });
        } catch (\Throwable $exception) {
            $this->error('Consolidation failed and was rolled back: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Consolidated successfully: {$result['profiles']} student assignment(s) updated, {$result['mappings']} eligibility mapping(s) retained, {$result['deleted']} duplicate row(s) removed.");

        return self::SUCCESS;
    }

    /** @return array{duplicate_ids: list<int>, student_reference_count: int, sponsorship_mapping_count: int} */
    private function buildPlan(bool $lock = false): array
    {
        $this->assertKnownForeignKeys();

        $query = DB::table('academic_programs')
            ->whereIn('program_id', [self::CANONICAL_ID, ...self::DUPLICATE_IDS])
            ->orderBy('program_id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->get()->keyBy('program_id');
        $canonical = $rows->get(self::CANONICAL_ID);
        if ($canonical === null || strcasecmp(trim($canonical->code), 'BSIT') !== 0
            || strcasecmp(trim($canonical->name), 'Bachelor of Science in Information Technology') !== 0) {
            throw new RuntimeException('Expected canonical BSIT program_id 12 was not found with the reviewed code and name. No records were changed.');
        }

        $duplicateIds = [];
        foreach (self::DUPLICATE_IDS as $id) {
            $candidate = $rows->get($id);
            if ($candidate === null) {
                continue;
            }

            foreach (['code', 'name', 'short_name', 'is_board_program', 'is_undergraduate', 'is_active'] as $field) {
                $same = in_array($field, ['code', 'name', 'short_name'], true)
                    ? mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $candidate->{$field})))
                        === mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $canonical->{$field})))
                    : (int) $candidate->{$field} === (int) $canonical->{$field};

                if (! $same) {
                    throw new RuntimeException("Program ID {$id} differs from canonical ID 12 in {$field}; manual review is required. No records were changed.");
                }
            }

            $duplicateIds[] = $id;
        }

        return [
            'duplicate_ids' => $duplicateIds,
            'student_reference_count' => DB::table('student_profiles')->whereIn('academic_program_id', $duplicateIds)->count(),
            'sponsorship_mapping_count' => DB::table('program_academic_program')->whereIn('academic_program_id', $duplicateIds)->distinct()->count('sponsorship_program_id'),
        ];
    }

    private function assertKnownForeignKeys(): void
    {
        $references = [];
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (($foreignKey['foreign_table'] ?? null) !== 'academic_programs'
                    || ! in_array('program_id', $foreignKey['foreign_columns'] ?? [], true)) {
                    continue;
                }

                foreach ($foreignKey['columns'] ?? [] as $column) {
                    $references[] = $table['name'].'.'.$column;
                }
            }
        }

        sort($references);
        $expected = ['program_academic_program.academic_program_id', 'student_profiles.academic_program_id'];
        sort($expected);

        if ($references !== $expected) {
            throw new RuntimeException('Academic program foreign-key references differ from the reviewed set. No records were changed.');
        }
    }
}
