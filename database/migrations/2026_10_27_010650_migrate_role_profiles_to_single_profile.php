<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function () {
            if (Schema::hasTable('worker_profiles') || Schema::hasTable('employer_profiles')) {
                $users = DB::table('users')->select('id')->get();

                foreach ($users as $user) {
                    $worker = DB::table('worker_profiles')->where('user_id', $user->id)->first();
                    $employer = DB::table('employer_profiles')->where('user_id', $user->id)->first();

                    DB::table('profiles')->insertOrIgnore([
                        'user_id' => $user->id,
                        'headline' => $worker?->headline,
                        'bio' => $worker?->bio,
                        'city_id' => $worker?->city_id ?? $employer?->city_id,
                        'skills' => $worker?->skills,
                        'completed_jobs_count' => $worker?->completed_jobs_count ?? 0,
                        'company_name' => $employer?->company_name,
                        'company_description' => $employer?->company_description,
                        'company_logo_path' => $employer?->company_logo_path,
                        'company_website' => $employer?->company_website,
                        'rating_avg' => $worker?->rating_avg ?? $employer?->rating_avg ?? 0.00,
                        'rating_count' => $worker?->rating_count ?? $employer?->rating_count ?? 0,
                        'is_active' => true,
                        'created_at' => $worker?->created_at ?? $employer?->created_at ?? now(),
                        'updated_at' => now(),
                    ]);
                }
            } else {
                $users = DB::table('users')->select('id')->get();

                foreach ($users as $user) {
                    DB::table('profiles')->insertOrIgnore([
                        'user_id' => $user->id,
                        'is_active' => true,
                        'completed_jobs_count' => 0,
                        'rating_avg' => 0.00,
                        'rating_count' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Data migration tidak bisa dikembalikan dengan aman.
    }
};
