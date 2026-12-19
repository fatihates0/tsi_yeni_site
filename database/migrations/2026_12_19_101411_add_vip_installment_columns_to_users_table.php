<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'vip_is_installment')) {
                $table->boolean('vip_is_installment')->default(false)->after('vip_billing_cycle');
            }
            if (! Schema::hasColumn('users', 'vip_installment_total')) {
                $table->unsignedSmallInteger('vip_installment_total')->nullable()->after('vip_is_installment');
            }
            if (! Schema::hasColumn('users', 'vip_installment_remaining')) {
                $table->unsignedSmallInteger('vip_installment_remaining')->nullable()->after('vip_installment_total');
            }
            if (! Schema::hasColumn('users', 'vip_installment_target_plan_id')) {
                $table->foreignId('vip_installment_target_plan_id')
                    ->nullable()
                    ->after('vip_installment_remaining')
                    ->constrained('vip_plans')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('users', 'vip_installment_target_cycle')) {
                $table->string('vip_installment_target_cycle', 20)->nullable()->after('vip_installment_target_plan_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'vip_installment_target_plan_id')) {
                $table->dropConstrainedForeignId('vip_installment_target_plan_id');
            }
            $columns = array_values(array_filter([
                'vip_is_installment',
                'vip_installment_total',
                'vip_installment_remaining',
                'vip_installment_target_cycle',
            ], fn (string $column): bool => Schema::hasColumn('users', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
