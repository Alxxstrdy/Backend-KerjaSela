# Laporan Kondisi Saat Ini — Backend FirstBusiness (Role-less + Midtrans)

**Tanggal:** 27 Oktober 2026  
**Branch:** `change_2`  
**Scope:** Backend Laravel 13 (API-only) di `C:\laragon3\www\firstbusiness`  
**Tujuan:** Dokumentasi kondisi kode yang berjalan saat ini setelah migrasi ke struktur role-less dan integrasi Midtrans.

---

## 1. Ringkasan

Backend ini berkonsep **role-less**. Satu akun user bisa bebas menjadi pemberi kerja maupun pelamar kapan saja, tanpa pembatasan role saat registrasi.

- **Satu profil per user** — Digabung menjadi tabel `profiles` (relasi `1:1` ke `users`).
- **Peran transaksi tetap ada** — `orders.worker_id` dan `orders.employer_id` tetap dipertahankan untuk menunjukkan siapa pelamar dan siapa pemberi kerja pada transaksi tersebut. Keduanya **bukan** role level akun.
- **API-only** — Sebagian besar route berada di `routes/api.php` dengan prefix `api/v1`, dikonsumsi oleh 2 FE terpisah (React Native & PHP Web).
- **Auth** — Menggunakan Laravel Sanctum (Personal Access Token).
- **Pembayaran** — Sudah terintegrasi dengan Midtrans Snap + webhook.

---

## 2. Arsitektur & Konsep

### 2.1 Konsep Role-less

Semua user bisa:
- Memasang task (`JobPost`) sebagai employer untuk task tersebut
- Melamar task (`JobApplication`) sebagai worker untuk task tersebut
- Berperan sebagai `employer` di satu order, dan sebagai `worker` di order lain secara bersamaan
- Memiliki data perusahaan di profilnya (opsional) tanpa harus "beralih role"

Yang membedakan peran hanyalah **konteks relasi**: `employer_id`/`worker_id` di tabel `orders`.

### 2.2 Tabel Utama

| Tabel | Keterangan |
| --- | --- |
| `users` | Akun utama (auth, identitas dasar). |
| `profiles` | Profil tunggal user (headline, bio, skills, kota, data perusahaan, rating, completed_jobs_count). PK = `user_id`. |
| `cities` | Master kota. |
| `categories` | Master kategori task. |
| `job_posts` | Task/lowongan pekerjaan. Milik `employer_id` (users). |
| `job_applications` | Lamaran worker ke job post. |
| `orders` | Transaksi hasil lamaran diterima. Punya `worker_id`, `employer_id`, `job_id`, `application_id`. |
| `order_submissions` | Bukti hasil kerja dari worker. |
| `order_status_histories` | Riwayat perubahan status order. |
| `notifications` | Notifikasi user. |
| `payments` | Data pembayaran Midtrans. |
| `payment_events` | Log event webhook Midtrans (untuk idempotent handling). |
| `personal_access_tokens` | Token Sanctum. |

---

## 3. Struktur Database (Role-less)

### 3.1 Tabel `profiles`

Tabel ini menggabungkan data yang sebelumnya terpisah di `worker_profiles` dan `employer_profiles`.

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| `user_id` | PK, FK ke `users` (cascade delete) | 1 user = 1 profil |
| `headline` | `string(150)`, nullable | Identitas profesional |
| `bio` | `text`, nullable | Deskripsi diri |
| `city_id` | FK ke `cities`, nullable | Kota |
| `skills` | `json`, nullable | Daftar keahlian (array) |
| `completed_jobs_count` | `unsignedInteger`, default 0 | Jumlah order yang selesai |
| `company_name` | `string(150)`, nullable | Nama perusahaan (opsional untuk semua akun) |
| `company_description` | `text`, nullable | Deskripsi perusahaan |
| `company_logo_path` | `string`, nullable | Path logo perusahaan |
| `company_website` | `string(255)`, nullable | Website perusahaan |
| `rating_avg` | `decimal(3,2)`, default 0.00 | Rata-rata rating |
| `rating_count` | `unsignedInteger`, default 0 | Jumlah review |
| `is_active` | `boolean`, default true | Status profil |
| `created_at`, `updated_at` | `timestamp` | Waktu dibuat/update |

### 3.2 Migrasi Role-less (Branch `change_2`)

Migrasi yang berjalan di branch ini:

| Migration | Status | Keterangan |
| --- | --- | --- |
| `2026_10_27_010648_create_profiles_table.php` | Ran | Membuat tabel `profiles` tunggal. |
| `2026_10_27_010650_migrate_role_profiles_to_single_profile.php` | Ran | Memigrasi data dari `worker_profiles` & `employer_profiles` ke `profiles` (dengan fallback data kosong jika ada). |
| `2026_10_27_010649_drop_role_profile_tables.php` | Ran | Menghapus tabel `worker_profiles` & `employer_profiles`. |

Migration lama `2026_10_21_131303_create_worker_profiles_table` dan `2026_10_21_131305_create_employer_profiles_table` tetap ada di history untuk kebutuhan riwayat, namun tabelnya sudah di-drop.

---

## 4. Model & Relasi

### 4.1 Model Utama

| Model | Keterangan |
| --- | --- |
| `App\Models\User` | `hasOne(Profile::class)`. Relasi transaksi: `jobPosts()` (employer), `applications()` (worker), `ordersAsWorker()`, `ordersAsEmployer()`, `notifications()`. Menggunakan `HasApiTokens`, `HasFactory`, `Notifiable`, `SoftDeletes`. |
| `App\Models\Profile` | PK `user_id`, `incrementing = false`. Casts: `skills` -> `array`, `completed_jobs_count` -> `int`, `rating_avg` -> `decimal:2`, `rating_count` -> `int`, `is_active` -> `bool`. Relasi `user()` dan `city()`. |
| `App\Models\City` | `hasMany(Profile::class)`. |
| `App\Models\JobPost` | Task/lowongan. Relasi `employer()` (User), `category()`, `city()`, `applications()`, `orders()`. Selalu di-load bersama `employer.profile`. |
| `App\Models\JobApplication` | Lamaran. Relasi `job()`, `worker()` (User dengan `profile`). |
| `App\Models\Order` | Transaksi. Relasi `job()`, `application()`, `worker()`, `employer()`, `submissions()`, `statusHistories()`, `payment()`. |
| `App\Models\Payment` / `PaymentEvent` | Data & log pembayaran Midtrans. |
| `App\Models\Notification` | Notifikasi user. |

### 4.2 File Lama yang Dihapus

Model, resource, dan factory untuk pola role-based sudah dibersihkan:
- `App\Models\WorkerProfile`, `App\Models\EmployerProfile`
- `App\Http\Resources\WorkerProfileResource`, `App\Http\Resources\EmployerProfileResource`
- `database/factories\WorkerProfileFactory`, `database/factories\EmployerProfileFactory`

---

## 5. Routing API (v1)

Semua route berada di `routes/api.php` dengan prefix `api/v1`. Total route saat ini **37** (berdasarkan kondisi branch `change_2`).

### 5.1 Publik (tanpa auth)

| Method | Endpoint | Controller | Keterangan |
| --- | --- | --- | --- |
| `GET` | `/home` | `HomeController@index` | Beranda (kategori, latest jobs, stats). Stats menggunakan `total_users` & `total_companies`. |
| `GET` | `/categories` | `CategoryController@index` | Master kategori |
| `GET` | `/cities` | `CityController@index` | Master kota |
| `GET` | `/jobs` | `JobController@index` | List task publik |
| `GET` | `/jobs/{slug}` | `JobController@show` | Detail task |
| `GET` | `/profiles/{username}` | `ProfileController@publicProfile` | Profil publik user aktif |
| `POST` | `/auth/register` | `AuthController@register` | Registrasi (throttle 6,1) |
| `POST` | `/auth/login` | `AuthController@login` | Login (throttle 10,1) |
| `GET` | `/order-submissions/{submission}/file` | `OrderSubmissionController@file` | Unduh bukti hasil kerja via signed URL (tanpa Authorization) |
| `POST` | `/webhooks/midtrans` | `MidtransWebhookController` | Webhook Midtrans **tanpa auth**, throttle 60,1, wajib verifikasi signature |

### 5.2 Terproteksi (auth:sanctum)

| Method | Endpoint | Controller | Keterangan |
| --- | --- | --- | --- |
| `GET` | `/auth/me` | `AuthController@me` | User saat ini + `profile` |
| `POST` | `/auth/logout` | `AuthController@logout` | Logout |
| `GET` | `/profile` | `ProfileController@show` | Profil pribadi |
| `PUT` | `/profile` | `ProfileController@update` | Update profil (payload `profile.*`) |
| `PUT` | `/profile/password` | `ProfileController@updatePassword` | Ganti password |
| `POST` | `/jobs` | `JobController@store` | Buat task |
| `GET` | `/my/jobs` | `JobController@myJobs` | Task milik saya |
| `PATCH` | `/jobs/{job}` | `JobController@update` | Update task |
| `DELETE` | `/jobs/{job}` | `JobController@destroy` | Hapus task |
| `POST` | `/jobs/{job}/publish` | `JobController@publish` | Publish task |
| `POST` | `/jobs/{job}/applications` | `ApplicationController@store` | Lamar task |
| `GET` | `/my/applications` | `ApplicationController@myApplications` | Lamaran saya |
| `GET` | `/jobs/{job}/applications` | `ApplicationController@index` | Daftar pelamar ke task saya |
| `POST` | `/applications/{application}/accept` | `ApplicationController@accept` | Terima lamaran |
| `POST` | `/applications/{application}/reject` | `ApplicationController@reject` | Tolak lamaran |
| `GET` | `/orders` | `OrderController@index` | List order saya (bisa sebagai worker/employer) |
| `GET` | `/orders/{order}` | `OrderController@show` | Detail order |
| `POST` | `/orders/{order}/start` | `OrderController@start` | Mulai pengerjaan |
| `POST` | `/orders/{order}/payment` | `PaymentController@store` | Buat/init pembayaran |
| `GET` | `/orders/{order}/payment` | `PaymentController@show` | Cek status pembayaran |
| `POST` | `/orders/{order}/pay` | `OrderController@pay` | Alternatif endpoint pembayaran |
| `POST` | `/orders/{order}/submit` | `OrderController@submit` | Submit hasil kerja |
| `GET` | `/orders/{order}/submissions` | `OrderController@submissions` | List submission order |
| `POST` | `/orders/{order}/approve` | `OrderController@approve` | Approve hasil kerja |
| `POST` | `/orders/{order}/cancel` | `OrderController@cancel` | Batalkan order |
| `GET` | `/notifications` | `NotificationController@index` | List notifikasi |
| `POST` | `/notifications/{notification}/read` | `NotificationController@read` | Tandai dibaca |

---

## 6. Kontrak API (Role-less)

### 6.1 Register

`POST /api/v1/auth/register` — **Tanpa field `role`.**

```json
{
  "name": "Nama Lengkap",
  "username": "username",
  "email": "email@contoh.com",
  "password": "password123",
  "phone": "081234567890",
  "headline": "Deskripsi singkat (opsional)",
  "city_id": 1
}
```

Saat register, `AuthController` akan **otomatis membuat** row `Profile` kosong untuk user tersebut.

### 6.2 Respons User

`UserResource` sekarang **menggantikan** `user.worker_profile` dan `user.employer_profile` dengan **satu objek `user.profile`**. Semua relasi user di load dengan pola role-less.

Contoh respons publik/login/me:

```json
{
  "data": {
    "id": 1,
    "name": "Siti Rahayu",
    "username": "siti_rahayu",
    "email": "siti@firstbusiness.test",
    "phone": "081234567892",
    "avatar_path": null,
    "is_active": true,
    "profile": {
      "headline": "UI/UX Designer & Frontend Developer",
      "bio": "4 tahun pengalaman di produk digital.",
      "skills": ["UI/UX Design", "Web Development", "Figma", "React", "Tailwind CSS"],
      "city": {
        "id": 3,
        "name": "Bandung"
      },
      "rating": {
        "average": 4.90,
        "count": 10
      },
      "completed_jobs_count": 5,
      "is_active": true,
      "company": {
        "name": null,
        "description": null,
        "website": null,
        "logo_path": null
      }
    }
  }
}
```

### 6.3 Update Profil

`PUT /api/v1/profile` — Menggunakan payload **`profile.*`**.

```json
{
  "name": "Nama Baru",
  "username": "username_baru",
  "email": "baru@contoh.com",
  "phone": "081234567890",
  "profile": {
    "headline": "Fullstack Developer",
    "bio": "Fokus Laravel & Vue",
    "city_id": 1,
    "skills": ["Laravel", "Vue.js", "MySQL"],
    "company_name": "Studio Kreatif",
    "company_description": "Agensi digital",
    "company_logo_path": null,
    "company_website": "https://studio-kreatif.test"
  }
}
```

Semua field `profile.*` bersifat fleksibel. Data perusahaan **opsional** untuk seluruh akun.

### 6.4 Statistik Home

`GET /api/v1/home` menggunakan key yang sudah disesuaikan dengan pola role-less:

| Sebelum | Sesudah |
| --- | --- |
| `total_workers` | `total_users` |
| `total_employers` | `total_companies` |

Contoh respons saat ini:

```json
{
  "data": {
    "total_jobs": 0,
    "total_users": 5,
    "total_companies": 1,
    "completed_orders": 0,
    "categories": [...],
    "latest_jobs": [...]
  }
}
```

*(Jumlah bisa berubah tergantung data yang ada di database.)*

---

## 7. Integrasi Midtrans

Sudah terintegrasi di branch `change_2` dengan arsitektur terpisah agar mudah dikembangkan.

### 7.1 Struktur Kode

| File/Folder | Keterangan |
| --- | --- |
| `app/Services/Payments/PaymentGatewayContract.php` | Interface untuk gateway pembayaran. |
| `app/Services/Payments/MidtransGateway.php` | Implementasi Midtrans Snap. |
| `app/Services/PaymentService.php` | Service layer untuk orchestrasi pembayaran. |
| `app/Http/Controllers/Api/V1/PaymentController.php` | Endpoint inisialisasi & cek pembayaran (`/orders/{order}/payment`). |
| `app/Http/Controllers/Api/V1/MidtransWebhookController.php` | Handler webhook Midtrans (tanpa auth). |
| `app/Http/Controllers/Api/V1/OrderController.php` | Memiliki method `pay()` sebagai jalur pembayaran order. |
| `config/payment.php` | Konfigurasi pembayaran (aktifkan mode simulasi/local). |
| `config/services.php` | Konfigurasi kredensial Midtrans. |

### 7.2 Tabel Pembayaran

| Tabel | Keterangan |
| --- | --- |
| `payments` | Menyimpan transaksi pembayaran (order_id, amount, status, snap_token/url, midtrans_order_id, dll). |
| `payment_events` | Mencatat payload webhook Midtrans untuk audit & penanganan idempotent. |

### 7.3 Alur Pembayaran

1. User yang terlibat di `orders` (biasanya pihak employer/pemesan) memulai pembayaran lewat endpoint terproteksi (`POST /orders/{order}/payment` atau `POST /orders/{order}/pay`).
2. `PaymentService` + `MidtransGateway` menghasilkan token/url Snap Midtrans (atau respons simulasi jika `PAYMENT_SIMULATION=true`).
3. Midtrans mengirim notifikasi ke `POST /api/v1/webhooks/midtrans` **tanpa middleware auth**.
4. `MidtransWebhookController` melakukan **verifikasi signature** Midtrans, mencatat ke `payment_events`, lalu mengupdate status `payments` dan `orders` secara idempotent.
5. FE bisa mengecek status pembayaran via `GET /orders/{order}/payment`.

---

## 8. Eager Loading & Resource

Untuk menjaga konsistensi respons FE:

| Sumber | Eager Load | Keterangan |
| --- | --- | --- |
| `AuthController` (`me`) | `profile.city` | User saat ini |
| `ProfileController` (`show/publicProfile`/`update`) | `profile.city` | Profil user |
| `HomeController` | `latestJobs.employer.profile` (kontekstual) | Beranda |
| `JobController` | `employer.profile` | List/detail/my jobs |
| `ApplicationController` | `worker.profile`, `job.emporter.profile` (variasi) | Lamaran |
| `OrderController` | `worker.profile`, `employer.profile`, `statusHistories.actor.profile`, `job`, `application`, `submissions` | Order & riwayat aksi |
| `UserResource` | `whenLoaded('profile')` | Membungkus profil lewat `ProfileResource` |
| `ProfileResource` | Menampilkan `headline`, `bio`, `skills`, `city`, `rating`, `completed_jobs_count`, `company` (object terpisah) | Format profil tunggal |

---

## 9. Kondisi Database Saat Ini

Setelah `migrate:fresh --seed --force` terakhir:

| Tabel | Jumlah | Keterangan |
| --- | --- | --- |
| `users` | 5 | Data dummy minimal |
| `profiles` | 5 | 1:1 ke `users`, sesuai struktur role-less |
| `cities` | Ada (dari `CitySeeder`) | Master kota |
| `categories` | Ada (dida
`CategorySeeder`) | Master kategori |
| `job_posts` | 0 | Belum ada task dummy (disederhanain) |
| `job_applications` | 0 | Belum ada lamaran |
| `orders` | 0 | Belum ada order |
| `payments` | 0 | Belum ada pembayaran |
| `notifications` | 0 | Belupada notifikasi |

### Akun Dummy (untuk testing)

Semua akun diverifikasi (`email_verified_at` = now), aktif (`is_active` = true), password sama: **`password123`**

| Nama | Username | Email | Tipe | Keterangan |
| --- | --- | --- | ---env | --- |
| `Admin FirstBusiness` | `admin` | `admin@firstbusiness.test` | General | Profil umum |
| `Budi Santoso` | `budi_santoso` | `budi@firstbusiness.test` | Employer-like | Ada `company_name` `PT Maju Bersama Digital` |
| `Siti Rahayu` | `siti_rahayu` | `siti@firstbusiness.test` | Worker-like | Ada `skills` UI/UX & Frontend |
| `Andi Wijaya` | `andiji_wijaya` | `andi@firstbusiness.test` | Worker-like | Ada `skills` Laravel & Vue |
| `Dewi Lestari` | `dewi_lestari` | `dewi@firstbusiness.test` | Worker-like | Ada `skills` Content & SEO |

> `DemoSeeder` saat ini **sudah disederhanain**. Sebelumnya bikin banyak task/lamaran/order, sekarang cuma bikin 5 akun + profilnya biar gampang dipakai buat testing login/registrasi/profile.

---

## 10. Catatan Penting

- **Jangan kembali ke pola role-based.** Gunakan `user->profile`, bukan `workerProfile`/`employerProfile`.
- **Peran transaksi beda dari role akun.** Tetap pakai `orders.worker_id` & `orders.employer_id`.
- **FE harus pakai `user.profile`.** Semua respon user yang melibatkan profil wajib konsisten dengan `UserResource`.
- **Webhook Midtrans jangan ditambah auth middleware.** Wajib verifikasi signature.
- **Signed URL untuk file submission** pakai middleware `signed` + `throttle:api`.
- **Data perusahaan opsional** untuk semua akun (bisa dipakai siapa aja).
- **Laravel Boost** sudah terinstall dengan MCP `laravel-boost` di `opencode.json`.
- **Jangan commit/push tanpa konfirmasi** sesuai aturan project. 

---

## 11. Referensi File Kunci

| File | Keterangan |
| --- | --- |
| `routes/api.php` | Definisi seluruh route API v1 |
| `app/Models/User.php`, `app/Models/Profile.php`, `app/Models/City.php` | Model & relasi role-less |
| `app/Http/Resources/UserResource.php`, `app/Http/Resources/ProfileResource.php` | Resource respons |
| `app/Http/Requests/Api/V1/RegisterRequest.php`, `app/Http/Requests/Api/V1/UpdateProfileRequest.php` | Validasi |
| `app/Http/Controllers/Api/V1/AuthController.php`, `ProfileController.php`, `HomeController.php`, `JobController.php`, `ApplicationController.php`, `OrderController.php`, `PaymentController.php`, `MidtransWebhookController.php` | Controller utama |
| `app/Services/PaymentService.php`, `app/Services/Payments/*` | Abstraksi pembayaran Midtrans |
| `database/migrations/*profiles*` | Migrasi role-less |
| `database/seeders/DatabaseSeeder.php`, `database/seeders/DemoSeeder.php`, `database/seeders/CitySeeder.php`, `database/seeders/CategorySeeder.php` | Seeder |
| `config/payment.php`, `config/services.php` | Konfigurasi Midtrans |
| `boost.json` | Konfigurasi Laravel Boost (saat ini cuma `opencode`) |