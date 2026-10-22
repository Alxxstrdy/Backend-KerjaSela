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
        Schema::create('job_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('slug', 200)->unique();
            $table->text('description');
            $table->foreignId('category_id')->constrained('categories')->restrictOnDelete();
            $table->string('work_mode', 20)->default('online');
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->string('address', 255)->nullable();
            $table->unsignedBigInteger('budget_min')->default(0);
            $table->unsignedBigInteger('budget_max')->default(0);
            $table->string('budget_type', 20)->default('fixed');
            $table->timestamp('deadline_at')->nullable();
            $table->unsignedTinyInteger('spots_total')->default(1);
            $table->unsignedTinyInteger('spots_filled')->default(0);
            $table->string('status', 20)->default('draft');
            $table->json('requirements')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('views_count')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'category_id']);
            $table->index(['status', 'work_mode']);
            $table->index(['status', 'city_id']);
            $table->index(['employer_id', 'status']);
            $table->index('deadline_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('job_posts');
    }
};
