# Laporan Perubahan Backend — Refactor Role-less FirstBusiness

**Tanggal:** 26 Oktober 2026  
**Scope:** Backend Laravel di `/var/www/html/firstbusiness`  
**Tujuan:** Menghapus konsep role akun “pencari task” dan “pemberi task”. Semua akun dapat memasang task sekaligus melamar task.

---

## 1. Ringkasan

Backend diubah dari konsep **dua peran akun** menjadi **satu akun tanpa role**.

Semua akun sekarang dapat:

- memasang task;
- melamar task;
- menjadi pemilik task pada suatu order;
- menjadi pelamar/pekerja pada order lain.

Peran teknis `worker_id` dan `employer_id` **tetap dipertahankan di tabel order** karena dibutuhkan untuk transaksi. Keduanya bukan lagi role level akun.

---

## 2. Perubahan Database

### 2.1 Tabel baru: `profiles`

Satu baris per user, menggabungkan data profesional dan info perusahaan.

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| `user_id` | PK, FK ke `users` | Satu user = satu profil, cascade delete |
| `headline` | string(150), nullable | Identitas profesional |
| `bio` | text, nullable | Deskripsi diri |
| `city_id` | FK ke `cities`, nullable | Kota |
| `skills` | JSON, nullable | Daftar keahlian |
| `completed_jobs_count` | unsigned int, default 0 | Jumlah order selesai |
| `company_name` | string(150), nullable | Info perusahaan, opsional |
| `company_description` | text, nullable | Deskripsi perusahaan |
| `company_logo_path` | string, nullable | Logo |
| `company_website` | string(255), nullable | Website |
| `rating_avg` | decimal(3,2), default 0 | Rating |
| `rating_count` | unsigned int, default 0 | Jumlah ulasan |
| `is_active` | boolean, default true | Status profil |
| `created_at`, `updated_at` | timestamp | — |

Migration:

- `2026_10_26_000001_create_profiles_table.php`
- `2026_10_26_000002_drop_role_profile_tables.php`

### 2.2 Migrasi data lama

Data dari `worker_profiles` dan `employer_profiles` digabung ke `profiles`:

- `headline`, `bio`, `skills`, `completed_jobs_count` → dari `worker_profiles`;
- `company_name`, `company_description`, `company_website`, `company_logo_path` → dari `employer_profiles`;
- `city_id` → kota worker, fallback kota employer;
- `rating_avg` dan `rating_count` → rating worker, fallback rating employer;
- `created_at` → timestamp worker/employer, fallback waktu migrasi.

Hasil migrasi:

- **16 user → 16 profil**;
- **5 akun memiliki info perusahaan**.

### 2.3 Tabel yang dihapus

- `worker_profiles`
- `employer_profiles`

Migration lama `create_worker_profiles_table` dan `create_employer_profiles_table` **tetap ada di repo** untuk kebutuhan riwayat. Saat `php artisan migrate`, kedua tabel dibuat lalu langsung di-drop oleh migration `000002`. Tabel finalnya sudah tidak ada.

### 2.4 Data lama tetap utuh

| Data | Jumlah |
| --- | ---: |
| Users | 16 |
| Profiles | 16 |
| Task | 30 |
| Lamaran | 114 |
| Order | 10 |
| Notifikasi | 9 |
| Tabel role lama | sudah tidak ada |

Tidak dilakukan reset seed.

---

## 3. Perubahan Model dan Relasi

### 3.1 Model baru

`App\Models\Profile`

- Primary key: `user_id`;
- `incrementing = false`;
- cast `skills` ke array;
- cast rating/count ke angka dan `is_active` ke boolean;
- relasi `user()` dan `city()`.

### 3.2 Model diubah

`App\Models\User`

- `profile(): HasOne`;
- relasi transaksi tetap: `jobPosts()`, `applications()`, `ordersAsWorker()`, `ordersAsEmployer()`, `notifications()`.

`App\Models\City`

- `profiles(): HasMany`.

### 3.3 Model dan class yang dihapus

- `WorkerProfile`
- `EmployerProfile`
- `WorkerProfileResource`
- `EmployerProfileResource`
- `WorkerProfileFactory`
- `EmployerProfileFactory`

---

## 4. Perubahan Kontrak API

Tidak ada endpoint yang dihapus. Total tetap **37 route** di `/api/v1`.

### 4.1 Register

`POST /api/v1/auth/register`

Tidak lagi menerima `role` atau `company_name`.

Field yang diterima:

```json
{
  "name": "Nama",
  "username": "username",
  "email": "email@contoh.com",
  "password": "password",
  "phone": "0812...",
  "headline": "Opsional",
  "city_id": 6
}
```

Backend selalu membuat satu baris `profiles` untuk user baru.

### 4.2 Bentuk respons user

`user.worker_profile` dan `user.employer_profile` **hilang**, diganti satu objek `user.profile`.

Contoh respons `GET /api/v1/profiles/siti_rahayu`:

```json
{
  "data": {
    "id": 2,
    "name": "Siti Rahayu",
    "username": "siti_rahayu",
    "profile": {
      "headline": "UI/UX Designer & Frontend Developer...",
      "bio": "...",
      "skills": ["UI/UX Design", "Web Development", "Figma", "React"],
      "rating": {
        "average": 4.9,
        "count": 37
      },
      "completed_jobs_count": 21,
      "is_active": true,
      "company": {
        "name": null,
        "description": null,
        "website": null,
        "logo_path": null
      },
      "city": {
        "id": 6,
        "name": "Bandung"
      }
    }
  }
}
```

### 4.3 Update profil

`PUT /api/v1/profile`

Payload berubah dari `worker` / `employer` menjadi satu objek `profile`:

```json
{
  "name": "Nama",
  "username": "username",
  "email": "email@contoh.com",
  "phone": "0812...",
  "profile": {
    "headline": "UI/UX Designer",
    "bio": "Deskripsi...",
    "city_id": 6,
    "skills": ["Figma", "React"],
    "company_name": "Studio Rani",
    "company_description": "Deskripsi perusahaan",
    "company_website": "https://contoh.com"
  }
}
```

Info perusahaan bersifat opsional untuk semua akun.

### 4.4 Statistik home

`GET /api/v1/home`

Key berubah:

| Sebelum | Sesudah |
| --- | --- |
| `total_workers` | `total_users` |
| `total_employers` | `total_companies` |

Contoh respons saat ini:

```json
{
  "total_jobs": 28,
  "total_users": 16,
  "total_companies": 5,
  "completed_orders": 2
}
```

### 4.5 Endpoint yang terpengaruh bentuk respons

- `POST /auth/register`
- `POST /auth/login`
- `GET /auth/me`
- `GET /profile`
- `PUT /profile`
- `GET /profiles/{username}`
- `GET /home`
- `GET /jobs`
- `GET /jobs/{slug}`
- `GET /my/jobs`
- `GET /my/applications`
- `GET /jobs/{job}/applications`
- `GET /orders`
- `GET /orders/{order}`

Semua relasi user sekarang memakai `profile`, bukan `worker_profile` atau `employer_profile`.

---

## 5. Perubahan Controller

| File | Perubahan |
| --- | --- |
| `AuthController` | Register selalu membuat `Profile`; login/me eager-load `profile.city` |
| `ProfileController` | Show/update/public profile memakai satu `profile`; update memakai payload `profile` |
| `HomeController` | Statistik memakai `total_users` dan `total_companies` |
| `JobController` | Eager-load `employer.profile`; reload relasi setelah increment views |
| `ApplicationController` | Eager-load `worker.profile` dan `job.employer.profile` |
| `OrderController` | Eager-load `worker.profile`, `employer.profile`, dan `statusHistories.actor.profile` |

Validasi:

- `RegisterRequest`: tanpa `role` dan `company_name`;
- `UpdateProfileRequest`: validasi `profile.*` dan `profile.company_*`.

---

## 6. Seeder, Factory, dan Test

- `ProfileFactory` baru, memiliki state `company()` untuk profil dengan info perusahaan;
- `DemoSeeder` memakai `Profile`, bukan dua model profil lama;
- `AuthTest` diperbarui, termasuk test `test_register_always_creates_a_single_profile_without_a_role`;
- `ModelRelationshipTest` diperbarui untuk relasi `user.profile`, `profile.user`, dan `city.profiles`.

---

## 7. Verifikasi yang Sudah Dilakukan

- `php -l` untuk seluruh file PHP yang berubah: lulus;
- `php artisan route:list --path=api/v1`: **37 route**;
- uji API langsung terhadap backend + MySQL nyata: **44/44 pemeriksaan lulus**;
  - register tanpa role;
  - register otomatis membuat satu profil;
  - update profil memakai payload `profile`;
  - profil publik;
  - akun demo pekerja dapat membuat task;
  - akun demo perusahaan dapat melamar task;
  - terima/tolak lamaran;
  - hapus task;
- data uji dibersihkan setelah pengujian;
- migrasi sudah dijalankan dan data lama tetap ada.

**Belum dijalankan:** PHPUnit backend, karena ekstensi `pdo_sqlite` tidak terpasang dan user MySQL tidak memiliki izin membuat database test.

---

## 8. Dampak bagi Frontend

Ganti semua akses:

```ts
user.worker_profile
user.employer_profile
```

menjadi:

```ts
user.profile
```

Sesuaikan field berikut:

```ts
profile.company.name
profile.company.description
profile.company.website
profile.headline
profile.bio
profile.skills
profile.rating.average
profile.rating.count
profile.completed_jobs_count
profile.city
```

Payload update profil juga harus memakai objek `profile`, bukan `worker` atau `employer`.

---

## 9. Catatan Deploy

1. Backup database terlebih dahulu.
2. Jalankan `php artisan migrate`.
3. Pastikan migration `2026_10_26_000001` dan `2026_10_26_000002` berstatus `Ran`.
4. Jangan rollback migration `000002` tanpa backup. Method `down()` hanya membuat ulang tabel kosong dan **tidak mengembalikan data lama**.
5. `worker_id` dan `employer_id` di tabel `orders` sengaja dipertahankan untuk peran transaksi.
6. Di level akun tidak ada lagi role.
7. Nama relasi `ordersAsWorker` dan `ordersAsEmployer` tetap ada karena menunjukkan posisi transaksi, bukan role akun.
8. Respons `GET /profiles/{username}` masih mengirim `email` dan `phone` seperti sebelumnya. Ini bukan bagian dari refactor role-less, tetapi perlu diketahui bila ingin menambah privasi profil publik.

---

## 10. Status Git

Perubahan backend belum di-commit. Karena baseline repo backend masih berupa skeleton Laravel, status Git mencampur pembangunan backend awal dengan refactor role-less.

File yang spesifik untuk refactor ini:

```text
database/migrations/2026_10_26_000001_create_profiles_table.php
database/migrations/2026_10_26_000002_drop_role_profile_tables.php
app/Models/Profile.php
app/Models/User.php
app/Models/City.php
app/Http/Resources/ProfileResource.php
app/Http/Resources/UserResource.php
app/Http/Requests/Api/V1/RegisterRequest.php
app/Http/Requests/Api/V1/UpdateProfileRequest.php
app/Http/Controllers/Api/V1/AuthController.php
app/Http/Controllers/Api/V1/ProfileController.php
app/Http/Controllers/Api/V1/HomeController.php
app/Http/Controllers/Api/V1/JobController.php
app/Http/Controllers/Api/V1/ApplicationController.php
app/Http/Controllers/Api/V1/OrderController.php
database/factories/ProfileFactory.php
database/seeders/DemoSeeder.php
tests/Feature/Api/V1/AuthTest.php
tests/Feature/ModelRelationshipTest.php
```

File lama yang dihapus:

```text
app/Models/WorkerProfile.php
app/Models/EmployerProfile.php
app/Http/Resources/WorkerProfileResource.php
app/Http/Resources/EmployerProfileResource.php
database/factories/WorkerProfileFactory.php
database/factories/EmployerProfileFactory.php
```
