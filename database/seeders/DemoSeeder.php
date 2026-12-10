<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('DemoSeeder dilewati di environment production.');

            return;
        }

        $cities = City::all();

        // Kredensial demo, bukan kredensial produksi. Bisa di-override via env.
        $password = env('DEMO_SEED_PASSWORD', 'password123');
        $hashedPassword = Hash::make($password);

        $users = [
            [
                'name' => 'Admin FirstBusiness',
                'username' => 'admin',
                'email' => 'admin@firstbusiness.test',
                'phone' => '081234567890',
                'headline' => 'Akun admin untuk testing',
                'bio' => 'Akun dummy untuk kebutuhan testing aplikasi.',
                'type' => 'general',
            ],
            [
                'name' => 'Budi Santoso',
                'username' => 'budi_santoso',
                'email' => 'budi@firstbusiness.test',
                'phone' => '081234567891',
                'headline' => 'Pemilik bisnis, mencari talenta digital',
                'bio' => 'PT Maju Bersama Digital - Sering membuka project untuk desain & pengembangan web.',
                'company_name' => 'PT Maju Bersama Digital',
                'company_description' => 'Digital agency yang fokus pada brand & web development.',
                'type' => 'employer',
            ],
            [
                'name' => 'Siti Rahayu',
                'username' => 'siti_rahayu',
                'email' => 'siti@firstbusiness.test',
                'phone' => '081234567892',
                'headline' => 'UI/UX Designer & Frontend Developer',
                'bio' => '4 tahun pengalaman di produk digital. Fokus pada desain antarmuka yang clean & user-friendly.',
                'skills' => ['UI/UX Design', 'Web Development', 'Figma', 'React', 'Tailwind CSS'],
                'type' => 'worker',
            ],
            [
                'name' => 'Andi Wijaya',
                'username' => 'andi_wijaya',
                'email' => 'andi@firstbusiness.test',
                'phone' => '081234567893',
                'headline' => 'Fullstack Developer Laravel + Vue',
                'bio' => 'Berpengalaman membangun aplikasi web & API untuk berbagai kebutuhan bisnis.',
                'skills' => ['Laravel', 'PHP', 'Vue.js', 'REST API', 'MySQL'],
                'type' => 'worker',
            ],
            [
                'name' => 'Dewi Lestari',
                'username' => 'dewi_lestari',
                'email' => 'dewi@firstbusiness.test',
                'phone' => '081234567894',
                'headline' => 'Content Writer & Social Media Specialist',
                'bio' => 'Ahli dalam copywriting, SEO content, dan strategi social media untuk brand.',
                'skills' => ['Content Writing', 'SEO', 'Social Media', 'Copywriting'],
                'type' => 'worker',
            ],
        ];

        $credentials = [];

        foreach ($users as $data) {
            $user = User::updateOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['name'],
                    'username' => $data['username'],
                    'password' => $hashedPassword,
                    'phone' => $data['phone'],
                    'email_verified_at' => now(),
                    'is_active' => true,
                    'remember_token' => Str::random(10),
                ],
            );

            $profileData = [
                'user_id' => $user->id,
                'headline' => $data['headline'] ?? null,
                'bio' => $data['bio'] ?? null,
                'city_id' => $cities->random()?->id,
                'skills' => $data['skills'] ?? null,
                'completed_jobs_count' => in_array($data['type'], ['worker']) ? rand(2, 15) : 0,
                'rating_avg' => in_array($data['type'], ['worker', 'employer']) ? rand(450, 500) / 100 : 0.00,
                'rating_count' => in_array($data['type'], ['worker', 'employer']) ? rand(5, 30) : 0,
                'is_active' => true,
            ];

            if (isset($data['company_name'])) {
                $profileData['company_name'] = $data['company_name'];
                $profileData['company_description'] = $data['company_description'] ?? null;
            }

            Profile::updateOrCreate(
                ['user_id' => $user->id],
                $profileData,
            );

            $credentials[] = [
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'password' => $password,
                'phone' => $user->phone,
            ];
        }

        $this->command?->newLine();
        $this->command?->info('=== DUMMY USERS (5 AKUN) ===');
        $this->command?->table(
            ['Name', 'Username', 'Email', 'Password', 'Phone'],
            array_map(fn ($c) => [$c['name'], $c['username'], $c['email'], $c['password'], $c['phone']], $credentials)
        );
        $this->command?->info('Semua akun diatas udah verified & aktif. Password sama untuk semua: password123');
        $this->command?->newLine();
    }
}
