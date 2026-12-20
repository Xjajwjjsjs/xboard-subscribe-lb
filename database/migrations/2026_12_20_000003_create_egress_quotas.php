<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('sub_lb_egress_quotas')) {
            Schema::create('sub_lb_egress_quotas', function (Blueprint $table) {
                $table->string('meter', 48)->primary();
                $table->unsignedInteger('capacity_gb');
                $table->integer('updated_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sub_lb_egress_quotas');
    }
};
