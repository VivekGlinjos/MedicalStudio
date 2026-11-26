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
        Schema::table('colleges', function (Blueprint $table) {
            if (!Schema::hasColumn('colleges', 'dean_name')) {
                $table->string('dean_name')->nullable()->after('remarks');
            }
            if (!Schema::hasColumn('colleges', 'principal_name')) {
                $table->string('principal_name')->nullable()->after('dean_contact');
            }
            if (!Schema::hasColumn('colleges', 'nodal_name')) {
                $table->string('nodal_name')->nullable()->after('principal_contact');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('colleges', function (Blueprint $table) {
            $dropCols = [];
            if (Schema::hasColumn('colleges', 'dean_name')) $dropCols[] = 'dean_name';
            if (Schema::hasColumn('colleges', 'principal_name')) $dropCols[] = 'principal_name';
            if (Schema::hasColumn('colleges', 'nodal_name')) $dropCols[] = 'nodal_name';
            if (!empty($dropCols)) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
