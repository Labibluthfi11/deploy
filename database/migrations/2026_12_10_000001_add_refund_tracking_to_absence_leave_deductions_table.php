<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absence_leave_deductions', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('refund_attendance_id')->nullable()->constrained('absensis')->nullOnDelete();
            $table->string('refund_reason', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('absence_leave_deductions', function (Blueprint $table) {
            $table->dropForeign(['refunded_by']);
            $table->dropForeign(['refund_attendance_id']);
            $table->dropColumn([
                'refunded_at',
                'refunded_by',
                'refund_attendance_id',
                'refund_reason',
            ]);
        });
    }
};
