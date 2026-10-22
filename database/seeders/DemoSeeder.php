<?php

namespace Database\Seeders;

use App\Enums\JobApplicationStatus;
use App\Enums\JobStatus;
use App\Enums\OrderStatus;
use App\Models\Category;
use App\Models\City;
use App\Models\EmployerProfile;
use App\Models\JobApplication;
use App\Models\JobPost;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\OrderSubmission;
use App\Models\User;
use App\Models\WorkerProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    /**
     * Data demo supaya frontend React bisa langsung dites tanpa data kosong:
     * 1 akun pemberi kerja, 1 akun pencari kerja, task, lamaran, dan order
     * di berbagai status.
     */
    public function run(): void
    {
        $cities = City::all();
        $subCategories = Category::whereNotNull('parent_id')->get();

        $employer = $this->seedEmployer(
            email: 'employer@firstbusiness.test',
            name: 'Budi Santoso',
            username: 'budi_santoso',
            company: 'PT Maju Bersama Digital',
            cityId: $cities->firstWhere('name', 'Jakarta Selatan')?->id,
            headline: 'Mencari talenta digital untuk kampanye brand dan pengembangan produk internal kami.',
        );

        $worker = $this->seedWorker(
            email: 'worker@firstbusiness.test',
            name: 'Siti Rahayu',
            username: 'siti_rahayu',
            cityId: $cities->firstWhere('name', 'Bandung')?->id,
            headline: 'UI/UX Designer & Frontend Developer dengan 4 tahun pengalaman di produk digital.',
            skills: ['UI/UX Design', 'Web Development', 'Figma', 'React'],
        );

        $extraEmployers = collect(range(1, 4))->map(function (int $index) use ($cities) {
            $user = User::factory()->create();
            $employerProfile = EmployerProfile::factory()->create([
                'user_id' => $user->id,
                'city_id' => $cities->random()->id,
            ]);

            return $user;
        });

        $extraWorkers = collect(range(1, 9))->map(function (int $index) use ($cities) {
            $user = User::factory()->create();
            WorkerProfile::factory()->create([
                'user_id' => $user->id,
                'city_id' => $cities->random()->id,
            ]);

            return $user;
        });

        $allWorkers = collect([$worker])->concat($extraWorkers);
        $allEmployers = collect([$employer])->concat($extraEmployers);

        $taskTemplates = [
            ['title' => 'Desain Landing Page Kampanye Ramadan', 'category' => 'UI/UX Design', 'budget' => [1500000, 3000000]],
            ['title' => 'Pembuatan Logo dan Identitas Brand Kedai', 'category' => 'Logo & Branding', 'budget' => [800000, 1500000]],
            ['title' => 'Pengembangan Website Landing Page Company Profile', 'category' => 'Web Development', 'budget' => [3000000, 6000000]],
            ['title' => 'Integrasi API Pembayaran pada Aplikasi Kasir', 'category' => 'Backend & API', 'budget' => [4000000, 8000000]],
            ['title' => 'Pembuatan Konten Instagram 30 Post', 'category' => 'Social Media', 'budget' => [900000, 1800000]],
            ['title' => 'Optimasi SEO Website Toko Online', 'category' => 'SEO', 'budget' => [1200000, 2500000]],
            ['title' => 'Penulisan Artikel Blog 10 Piece', 'category' => 'Artikel Blog', 'budget' => [700000, 1400000]],
            ['title' => 'Voice Over Video Promo 60 Detik', 'category' => 'Voice Over', 'budget' => [400000, 900000]],
            ['title' => 'Edit Video YouTube 5 Video 10 Menit', 'category' => 'Video Editing', 'budget' => [1000000, 2200000]],
            ['title' => 'Animasi Produk 3D 30 Detik', 'category' => 'Animasi 2D/3D', 'budget' => [3500000, 7000000]],
            ['title' => 'Foto Produk Katalog 50 Foto', 'category' => 'Product Photography', 'budget' => [2000000, 4500000]],
            ['title' => 'Pembukuan Bulanan UMKM 3 Bulan', 'category' => 'Akuntansi', 'budget' => [900000, 1800000]],
            ['title' => 'Konsultasi Strategi Bisnis UMKM', 'category' => 'Konsultasi Bisnis', 'budget' => [500000, 1200000]],
            ['title' => 'Pengajaran Matematika SMA 20 Jam', 'category' => 'Private Tutor', 'budget' => [800000, 1600000]],
            ['title' => 'Pemasangan AC Split 4 Unit', 'category' => 'Instalasi AC & Genset', 'budget' => [1200000, 2500000]],
            ['title' => 'Pembuatan Aplikasi Android Native', 'category' => 'Mobile App', 'budget' => [6000000, 12000000]],
            ['title' => 'Analisis Data Penjualan Dashboard', 'category' => 'Data Science', 'budget' => [2500000, 5000000]],
            ['title' => 'Setup CI/CD dan Cloud Server', 'category' => 'DevOps', 'budget' => [2000000, 4500000]],
            ['title' => 'Terjemahan Dokumen Teknis 200 Halaman', 'category' => 'Terjemahan', 'budget' => [1500000, 3000000]],
            ['title' => 'Iklan Media Sosial Kampanye Ramadan', 'category' => 'Digital Ads', 'budget' => [1000000, 3000000]],
        ];

        $jobPosts = collect();

        foreach (range(0, 29) as $index) {
            $template = $taskTemplates[$index % count($taskTemplates)];
            $category = $subCategories->firstWhere('name', $template['category']) ?? $subCategories->random();
            $owner = $allEmployers->random();
            $isDraft = $index % 11 === 10;

            $jobPost = JobPost::factory()->create([
                'employer_id' => $owner->id,
                'title' => $template['title'].($index >= count($taskTemplates) ? ' #'.($index + 1) : ''),
                'slug' => Str::slug($template['title']).'-'.Str::lower(Str::random(6)),
                'category_id' => $category->id,
                'work_mode' => $index % 3 === 0 ? 'online' : ($index % 3 === 1 ? 'onsite' : 'hybrid'),
                'city_id' => $cities->random()->id,
                'budget_min' => $template['budget'][0],
                'budget_max' => $template['budget'][1],
                'budget_type' => $index % 4 === 0 ? 'hourly' : 'fixed',
                'spots_total' => ($index % 5 === 0) ? 3 : 1,
                'spots_filled' => 0,
                'status' => $isDraft ? JobStatus::Draft : JobStatus::Published,
                'published_at' => $isDraft ? null : now()->subDays($index),
                'deadline_at' => now()->addDays(($index % 20) + 3),
            ]);

            $jobPosts->push($jobPost);
        }

        $publishedJobs = $jobPosts->filter(fn (JobPost $job) => $job->status === JobStatus::Published);

        $orderStatuses = [
            OrderStatus::Created,
            OrderStatus::Paid,
            OrderStatus::InProgress,
            OrderStatus::Submitted,
            OrderStatus::Completed,
            OrderStatus::Cancelled,
        ];

        $acceptedApplications = collect();

        foreach ($publishedJobs as $jobIndex => $job) {
            $applicants = $allWorkers->random(min(4, $allWorkers->count()));

            foreach ($applicants as $applicantIndex => $applicant) {
                $status = match (true) {
                    $jobIndex % 3 === 0 && $applicantIndex === 0 => JobApplicationStatus::Accepted,
                    $applicantIndex === 1 && $jobIndex % 4 === 0 => JobApplicationStatus::Rejected,
                    default => JobApplicationStatus::Pending,
                };

                $application = JobApplication::factory()->create([
                    'job_id' => $job->id,
                    'worker_id' => $applicant->id,
                    'offered_price' => $job->budget_min,
                    'status' => $status,
                    'applied_at' => now()->subDays($applicantIndex + 1),
                    'responded_at' => $status->isFinal() ? now()->subDays($applicantIndex) : null,
                ]);

                if ($status === JobApplicationStatus::Accepted) {
                    $acceptedApplications->push($application);
                }
            }
        }

        foreach ($acceptedApplications as $index => $application) {
            $job = $application->job;
            $status = $orderStatuses[$index % count($orderStatuses)];

            $order = Order::factory()->create([
                'job_id' => $job->id,
                'application_id' => $application->id,
                'worker_id' => $application->worker_id,
                'employer_id' => $job->employer_id,
                'agreed_price' => $application->offered_price ?? $job->budget_min,
                'platform_fee' => (int) round(($application->offered_price ?? $job->budget_min) * 0.05),
                'status' => $status,
                'due_at' => now()->addDays(7),
                'paid_at' => $status->value >= OrderStatus::Paid->value ? now()->subDays(3) : null,
                'started_at' => in_array($status, [OrderStatus::InProgress, OrderStatus::Submitted, OrderStatus::Completed], true) ? now()->subDays(2) : null,
                'submitted_at' => in_array($status, [OrderStatus::Submitted, OrderStatus::Completed], true) ? now()->subDay() : null,
                'completed_at' => $status === OrderStatus::Completed ? now()->subHours(10) : null,
                'cancelled_at' => $status === OrderStatus::Cancelled ? now()->subDay() : null,
                'cancel_reason' => $status === OrderStatus::Cancelled ? 'Pekerja membatalkan karena bentrok jadwal.' : null,
            ]);

            $this->seedOrderHistory($order, $status);

            if (in_array($status, [OrderStatus::Submitted, OrderStatus::Completed], true)) {
                OrderSubmission::factory()->create([
                    'order_id' => $order->id,
                    'worker_id' => $order->worker_id,
                    'revision_number' => 1,
                ]);
            }

            $job->increment('spots_filled');
        }

        $this->seedNotifications($employer, $worker);

        $this->command?->info('Demo data siap: 1 employer, 1 worker, '.$jobPosts->count().' task, '.$acceptedApplications->count().' order.');
    }

    private function seedEmployer(
        string $email,
        string $name,
        string $username,
        string $company,
        ?int $cityId,
        string $headline,
    ): User {
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'username' => $username,
                'password' => 'password',
                'phone' => '081234567890',
                'email_verified_at' => now(),
                'is_active' => true,
            ],
        );

        EmployerProfile::updateOrCreate(
            ['user_id' => $user->id],
            [
                'company_name' => $company,
                'description' => $headline,
                'city_id' => $cityId,
                'rating_avg' => 4.80,
                'rating_count' => 24,
                'is_active' => true,
            ],
        );

        return $user;
    }

    private function seedWorker(
        string $email,
        string $name,
        string $username,
        ?int $cityId,
        string $headline,
        array $skills,
    ): User {
        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'username' => $username,
                'password' => 'password',
                'phone' => '081298765432',
                'email_verified_at' => now(),
                'is_active' => true,
            ],
        );

        WorkerProfile::updateOrCreate(
            ['user_id' => $user->id],
            [
                'headline' => $headline,
                'bio' => $headline,
                'city_id' => $cityId,
                'skills' => $skills,
                'rating_avg' => 4.90,
                'rating_count' => 37,
                'completed_jobs_count' => 21,
                'is_active' => true,
            ],
        );

        return $user;
    }

    private function seedOrderHistory(Order $order, OrderStatus $currentStatus): void
    {
        $path = [];
        $from = OrderStatus::Created;

        foreach (OrderStatus::cases() as $case) {
            if ($case === OrderStatus::Cancelled) {
                continue;
            }

            $path[] = $case;

            if ($case === $currentStatus) {
                break;
            }
        }

        if ($currentStatus === OrderStatus::Cancelled) {
            $path = [OrderStatus::Created, OrderStatus::Paid, OrderStatus::Cancelled];
        }

        foreach ($path as $step => $status) {
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => $step === 0 ? null : $path[$step - 1],
                'to_status' => $status,
                'actor_id' => $status === OrderStatus::Paid || $status === OrderStatus::Completed
                    ? $order->employer_id
                    : $order->worker_id,
                'note' => null,
            ]);
        }
    }

    private function seedNotifications(User $employer, User $worker): void
    {
        Notification::create([
            'user_id' => $employer->id,
            'type' => 'system',
            'title' => 'Selamat datang di FirstBusiness',
            'body' => 'Lengkapi profil perusahaan Anda agar lebih mudah dipercaya.',
            'data' => ['action' => 'complete_profile'],
        ]);

        Notification::create([
            'user_id' => $worker->id,
            'type' => 'system',
            'title' => 'Selamat datang di FirstBusiness',
            'body' => 'Jelajahi task yang tersedia dan kirim lamaran pertamamu.',
            'data' => ['action' => 'browse_jobs'],
        ]);
    }
}
