<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX_NAME = 'academic_programs_normalized_code_unique';

    public function up(): void
    {
        $duplicates = DB::table('academic_programs')
            ->selectRaw('LOWER(TRIM(code)) AS normalized_code, COUNT(*) AS duplicate_count')
            ->groupByRaw('LOWER(TRIM(code))')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('normalized_code')
            ->pluck('normalized_code')
            ->all();

        if ($duplicates !== []) {
            throw new \RuntimeException(
                'Duplicate academic program codes must be reviewed and consolidated before this migration. '
                .'Run the approved academic-program consolidation command, then retry migration.'
            );
        }

        Schema::table('academic_programs', function (Blueprint $table): void {
            $table->string('normalized_code', 50)->virtualAs('LOWER(TRIM(code))');
            $table->unique('normalized_code', self::INDEX_NAME);
        });
    }

    public function down(): void
    {
        Schema::table('academic_programs', function (Blueprint $table): void {
            $table->dropUnique(self::INDEX_NAME);
            $table->dropColumn('normalized_code');
        });
    }
};
