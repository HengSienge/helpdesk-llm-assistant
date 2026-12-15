<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('requester_name', 120);
            $table->string('requester_email', 190);
            $table->string('subject', 200);
            $table->text('body');
            $table->string('status', 32)->default('pending');
            $table->string('category', 32)->nullable();
            $table->string('priority', 32)->nullable();
            $table->decimal('confidence', 3, 2)->nullable();
            $table->text('classification_reasoning')->nullable();
            $table->text('suggested_reply')->nullable();
            $table->boolean('injection_flagged')->default(false);
            $table->timestamp('triaged_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('category');
            $table->index('priority');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
