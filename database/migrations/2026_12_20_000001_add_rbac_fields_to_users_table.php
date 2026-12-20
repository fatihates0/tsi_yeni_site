<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_super_admin')->default(false)->index()->after('role');
            $table->string('admin_status', 20)->default('active')->after('is_super_admin');
            $table->unsignedSmallInteger('hierarchy_level')->default(0)->after('admin_status');
            $table->text('admin_notes')->nullable()->after('hierarchy_level');
            $table->timestamp('last_admin_login_at')->nullable()->after('admin_notes');
        });

        DB::table('users')
            ->where('role', 'admin')
            ->update([
                'is_super_admin' => true,
                'admin_status' => 'active',
                'hierarchy_level' => 100,
            ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['is_super_admin']);
            $table->dropColumn([
                'is_super_admin',
                'admin_status',
                'hierarchy_level',
                'admin_notes',
                'last_admin_login_at',
            ]);
        });
    }
};
