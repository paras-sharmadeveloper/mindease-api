<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('rescheduled_at')->nullable()->after('cancelled_at');
            $table->unsignedSmallInteger('reschedule_count')->default(0)->after('rescheduled_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['rescheduled_at', 'reschedule_count']);
        });
    }
};
