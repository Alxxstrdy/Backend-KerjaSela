<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hapus permanen fitur Pengalaman, Portofolio, dan Informasi Pekerjaan.
     */
    public function up(): void
    {
        Schema::dropIfExists('profile_portfolios');
        Schema::dropIfExists('profile_experiences');

        $columns = array_values(array_filter(
            ['work_area', 'availability', 'vehicle', 'equipment', 'preferred_job_types'],
            fn (string $column): bool => Schema::hasColumn('profiles', $column),
        ));

        if ($columns !== []) {
            Schema::table('profiles', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('work_area', 120)->nullable()->after('city_id');
            $table->json('availability')->nullable()->after('work_area');
            $table->string('vehicle', 120)->nullable()->after('availability');
            $table->text('equipment')->nullable()->after('vehicle');
            $table->json('preferred_job_types')->nullable()->after('equipment');
        });

        Schema::create('profile_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 150);
            $table->string('type', 30)->default('work');
            $table->text('description')->nullable();
            $table->date('started_at')->nullable();
            $table->date('ended_at')->nullable();
            $table->boolean('is_current')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'started_at']);
        });

        Schema::create('profile_portfolios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('category', 80)->nullable();
            $table->string('image_path');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }
};
