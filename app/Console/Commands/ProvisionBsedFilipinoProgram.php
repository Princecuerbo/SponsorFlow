<?php

namespace App\Console\Commands;

use Database\Seeders\AcademicProgramSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProvisionBsedFilipinoProgram extends Command
{
    protected $signature = 'academic-programs:provision-bsed-filipino {--apply : Insert the reviewed missing program}';

    protected $description = 'Plan or add the approved BSEd-Fil catalog entry without changing existing records';

    private const CODE = 'BSEd-Fil';

    private const NAME = 'Bachelor of Secondary Education major in Filipino';

    public function handle(): int
    {
        try {
            $existing = $this->matchingRows();
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($existing !== null) {
            $this->info("BSEd-Fil is already represented by program_id {$existing->program_id}; no change is needed.");

            return self::SUCCESS;
        }

        $this->line('BSEd-Fil — '.self::NAME.' is missing.');
        if (! $this->option('apply')) {
            $this->warn('Dry run only. No database changes were made. Use --apply after approving this catalog entry.');

            return self::SUCCESS;
        }

        if ($this->input->isInteractive()
            && ! $this->confirm('Add the reviewed BSEd-Fil program without changing other catalog rows?')) {
            $this->info('Cancelled. No database changes were made.');

            return self::SUCCESS;
        }

        try {
            $programId = DB::transaction(function (): int {
                // Recheck all code/name matches under the write transaction.
                $existing = $this->matchingRows(lock: true);
                if ($existing !== null) {
                    return (int) $existing->program_id;
                }

                $definition = collect(AcademicProgramSeeder::definitions())
                    ->first(fn (array $program): bool => strcasecmp($program['code'], self::CODE) === 0);
                if ($definition === null || $definition['name'] !== self::NAME) {
                    throw new RuntimeException('The reviewed BSEd-Fil seeder definition is missing or has changed. No records were written.');
                }

                $now = now();
                return (int) DB::table('academic_programs')->insertGetId([
                    ...$definition,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], 'program_id');
            });
        } catch (\Throwable $exception) {
            $this->error('Provisioning failed and was rolled back: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("BSEd-Fil is available as program_id {$programId}.");

        return self::SUCCESS;
    }

    private function matchingRows(bool $lock = false): ?object
    {
        $rows = DB::table('academic_programs')->orderBy('program_id');

        if ($lock) {
            $rows->lockForUpdate();
        }

        $normalize = static fn (string $value): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)));
        $matches = $rows->get();
        $byCode = $matches->filter(fn (object $row): bool => $normalize((string) $row->code) === $normalize(self::CODE));
        $byName = $matches->filter(fn (object $row): bool => $normalize((string) $row->name) === $normalize(self::NAME));

        if ($byCode->count() > 1) {
            throw new RuntimeException('Multiple BSEd-Fil code matches exist. Resolve the catalog duplicates before provisioning.');
        }

        if ($byCode->isNotEmpty()) {
            $row = $byCode->first();
            if ($normalize((string) $row->name) !== $normalize(self::NAME)) {
                throw new RuntimeException('BSEd-Fil code is already assigned to a different degree. No records were changed.');
            }

            return $row;
        }

        if ($byName->isNotEmpty()) {
            throw new RuntimeException('The Filipino education degree already exists under a different code. Review it before provisioning.');
        }

        return null;
    }
}
