<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('support_requests', 'uuid')) {
                $table->string('uuid', 36)->nullable()->unique()->after('id');
            }
        });

        $rows = DB::table('support_requests')->get(['id', 'uuid', 'request_no']);
        $usedNos = DB::table('support_requests')
            ->whereNotNull('request_no')
            ->pluck('request_no')
            ->all();
        $usedSet = array_fill_keys($usedNos, true);

        foreach ($rows as $row) {
            $updates = [];
            if (! $row->uuid) {
                $updates['uuid'] = (string) Str::uuid();
            }
            if (! $row->request_no || preg_match('/^DM-0+\d+$/', (string) $row->request_no)) {
                do {
                    $candidate = 'DM-' . random_int(10000, 99999);
                } while (isset($usedSet[$candidate]));
                $usedSet[$candidate] = true;
                $updates['request_no'] = $candidate;
            }
            if (! empty($updates)) {
                DB::table('support_requests')->where('id', $row->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            if (Schema::hasColumn('support_requests', 'uuid')) {
                $table->dropUnique(['uuid']);
                $table->dropColumn('uuid');
            }
        });
    }
};
