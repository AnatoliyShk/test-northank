<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_reports', function (Blueprint $table) {
            $table->id();
            $table->string('partner');
            $table->date('day');
            $table->string('code');
            $table->unsignedInteger('campaign')->nullable();
            $table->integer('registrations');
            $table->integer('first_deposits');
            $table->bigInteger('commission_minor');
            $table->unique(['partner', 'day', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_reports');
    }
};
