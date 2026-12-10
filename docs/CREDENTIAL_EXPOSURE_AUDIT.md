# Credential Exposure Audit & Remediation — KerjaSela Backend

Tanggal: 2026-11-29

Status: **Audit selesai. Tidak ada secret yang dicetak. Rotasi kredensial dan keputusan history cleanup masih menunggu user. Tidak ada rewrite history, force push, commit, push, deploy, migrasi, akses DB production, atau transaksi yang dilakukan.**

Semua temuan di bawah disajikan dalam bentuk **redacted**. Nilai kredensial, host, user, password, dan secret tidak dicantumkan.

---

## 1. Ruang lingkup audit

- Git history seluruh ref yang tersedia lokal, fokus pada `test_db.php` dan file konfigurasi/debug.
- Working tree, staged files, file environment, test scripts, seeder, dan dokumentasi.
- `.gitignore` dan aturan ignore turunan.
- Remote Git, branch, tag, reflog, dan stash.
- Tooling secret scanning lokal.
- Dampak terhadap Midtrans Sandbox Verification yang sedang direncanakan.

Batasan: tidak ada query ke layanan pihak ketiga, tidak ada login using kredensial lama, dan tidak ada percobaan koneksi ke database production.

---

## 2. Ringkasan eksekutif

| Temuan | Severity | Status |
|---|---|---|
| Kredensial DB hardcoded pernah ada di `test_db.php` pada history commit `5d43ba1b` | **High** | Tidak lagi di working tree, tetapi masih di history dan remote-tracking `rizandi/main`. **Perlu rotasi.** |
| Commit yang sama tidak ditemukan di remote upstream `origin` | Info | Tidak ada indikasi masuk ke upstream Laravel. |
| `.env` lokal memuat kunci Midtrans berprefix Production | Medium | Tidak tracked, tidak dicetak, tidak dipakai. Rotasi hanya bila pernah terekspos. |
| `DemoSeeder` memiliki password demo hardcoded dan dipanggil oleh `DatabaseSeeder` | Medium | Diberi guard production + env override pada perbaikan ini. |
| Tidak ada `.env` yang pernah ter-track di history | Info | `git ls-files`/history menunjukkan hanya `.env.example` yang tracked. |
| Tool secret scanning tersistem tidak tersedia | Info | Scan lokal redacted ditambahkan sebagai script opsional. |

Kesimpulan: **kredensial DB lama harus dianggap exposed** sampai dirotasi, karena commit yang memuatnya dapat dijangkau dari remote project.

---

## 3. Fase 1 — Hasil audit

### 3.1 Git history

| Item | Hasil redacted |
|---|---|
| File terdampak | `test_db.php` |
| Commit pengenalan | `5d43ba1b` (2026-10-28, `tambah kota seeder`) |
| Hash lengkap | `5d43ba1bc0452950a86a7eeb82d98ee60a833901` |
| Isi commit | Terdeteksi pola DSN database + `new PDO` dengan nilai literal. Nilai tidak dicetak. |
| Branch lokal | `main` |
| Remote-tracking | `rizandi/main` |
| Remote lain | Tidak terdeteksi di `origin/*` |
| Tag | Tidak ada tag yang memuat commit ini |
| Stash | Stash backup sebelum pull tidak memuat `test_db.php` atau pola kredensial |
| Reflog | Commit masih muncul pada reflog/fetch/pull lokal |

Interpretasi: kredensial kemungkinan besar sudah pernah masuk ke remote project `rizandi`. Status public/private repository **tidak dapat dipastikan tanpa akses akun/API** dan tidak saya ubah. User perlu memeriksa visibility, collaborator, fork, dan clone.

### 3.2 Remote

Remote tersedia lokal (URL disaring):

| Nama | Keterangan |
|---|---|
| `origin` | Upstream Laravel di GitHub, banyak branch/tag upstream |
| `composer` | Upstream Laravel di GitHub |
| `rizandi` | Repository project KerjaSela/First-Business di GitHub |

Tidak ada token yang terlihat pada URL remote setelah proses redaction. Remote tidak diubah.

### 3.3 Working tree dan staged files

- Working tree memiliki banyak perubahan lokal yang sudah ada sebelumnya; semuanya dipertahankan.
- `git diff --cached` kosong: **tidak ada file yang staged**.
- `.env` tidak tracked; hanya `.env.example` yang tracked.
- `git check-ignore` mengonfirmasi `.env` dan file `.env.*` lokal diabaikan.
- File `test_db.php` saat ini env-driven dan tidak aktif sampai variabel diagnostic eksplisit diisi. Tidak ada kredensial hardcoded lagi di working tree.
- `test_mid.php` tidak mengandung kredensial hardcoded dan bersifat sandbox-only.

### 3.4 File konfigurasi dan script

| Lokasi | Hasil |
|---|---|
| `config/*.php` | Secrets dibaca melalui `env()`/`config()`. Tidak ditemukan nilai kredensial literal. |
| `.env.example` | Hanya placeholder kosong; aman. |
| `phpunit.xml` | Test DB terpisah dan simulation flag; tidak ada secret. |
| `test_db.php` | Sudah dinetralisir; default `DISABLED`. |
| `test_mid.php` | Tidak ada secret; guard sandbox aktif. |
| `docs/` | Tidak ada secret; dokumen Midtrans menggunakan placeholder/redaction. |
| Log aplikasi | Tidak ditemukan pola kredensial pada `storage/logs`. |

### 3.5 Temuan tambahan

`database/seeders/DemoSeeder.php` memuat password demo literal dan dipanggil oleh `DatabaseSeeder`. Karena akun yang dibuat adalah akun dummy bukan produksi, ini bukan kredensial produksi, tetapi berisiko bila seeder dijalankan di environment production. Sudah ditambahkan guard production dan override env `DEMO_SEED_PASSWORD`.

---

## 4. Daftar kredensial terindikasi terpapar

Tanpa nilai:

1. **Kredensial database lama pada `test_db.php`**
   - Jenis: host/port/database/user/password MySQL.
   - Lokasi: history commit `5d43ba1b`.
   - Status: tidak lagi di working tree, masih di history/remote.
   - Tindakan: **rotasi manual wajib**. Jangan gunakan kredensial lama untuk login/verifikasi.

2. **Kunci Midtrans berprefix Production di `.env` lokal**
   - Jenis: server key/client key Midtrans.
   - Lokasi: `.env` lokal yang diabaikan Git.
   - Status: tidak ter-track dan tidak terdapat di history berdasarkan audit. Tidak ada bukti masuk remote/log.
   - Tindakan: jangan dipakai untuk Sandbox. Rotasi hanya jika user menilai pernah terekspos.

3. **Password demo pada `DemoSeeder`**
   - Jenis: kredensial akun dummy.
   - Lokasi: source seeder.
   - Status: bukan kredensial produksi; guard production ditambahkan.
   - Tindakan: tidak perlu rotasi, pastikan seeder tidak dijalankan di production.

Tidak ditemukan kredensial AWS, GitHub, mail, atau provider lain yang tertanam di source app yang ter-track.

---

## 5. Fase 2 — Rotasi manual yang diperlukan

### 5.1 Kredensial database lama (prioritas tertinggi)

Lakukan sendiri melalui panel hosting / database administrator:

1. Login ke panel hosting atau database manager menggunakan akun administrator, **bukan** kredensial lama yang terekspos.
2. Identifikasi database aplikasi KerjaSela dan user database yang terkait.
3. Buat password baru yang kuat, atau lebih baik buat user database baru dengan privileges minimum hanya untuk database tersebut.
4. Perbarui secret store / `.env` pada environment yang benar-benar memakai kredensial itu. Jangan menempelkan nilai ke chat, ticketing publik, screenshot, atau commit.
5. Jika aplikasi memakai queue/worker/scheduler, restart atau reload agar konfigurasi baru terbaca.
6. Cabut atau ganti kredensial lama setelah deployment konfigurasi baru berhasil.
7. Verifikasi aplikasi dengan kredensial baru. Jangan mencoba login memakai kredensial lama.
8. Jika password yang sama dipakai di layanan lain, rotasi juga di layanan tersebut.

### 5.2 Midtrans Production keys di `.env` lokal

Tidak saya ubah dan tidak saya pakai. Jika menurut user kunci tersebut pernah dibagikan/ter-commit/ter-log:

1. Buka **Midtrans Production Dashboard** → **Settings → Access Keys**.
2. Regenerate Server Key dan/atau Signature Secret Key/Client Key yang terdampak.
3. Simpan nilai baru hanya di secret store lingkungan Production.
4. Cabut kunci lama.
5. Jangan gunakan kunci Production untuk verifikasi Sandbox.

Jika tidak pernah terekspos di luar `.env` lokal yang terabaikan, rotasi dapat ditunda sampai ada keputusan keamanan user.

### 5.3 Password demo

Tidak perlu rotasi. Pastikan `DemoSeeder` tidak dijalankan di Production; guard sudah ditambahkan.

---

## 6. Fase 3 — Rekomendasi Git history cleanup

### 6.1 Apakah perlu dibersihkan

**Rekomendasi: ya, bila repository `rizandi` public, memiliki collaborator/fork, atau kredensial lama masih valid.** Jika private dan segera dirotasi, risikonya lebih rendah, tetapi secret tetap dapat dibaca oleh siapa pun yang memiliki clone lama.

Poin penting:

- Rotasi kredensial adalah kontrol utama. History rewrite **tidak** membatalkan kredensial yang sudah bocor.
- Commit `5d43ba1b` dapat dijangkau dari `main` dan `rizandi/main`.
- Tidak ada tag yang memuat commit tersebut.
- Remote `origin` adalah upstream Laravel; **jangan** melakukan rewrite/force push ke upstream tersebut.
- Fork, clone lokal, cache GitHub, dan backup mungkin tetap menyimpan commit lama setelah rewrite.

### 6.2 Risiko rewrite

- Semua hash commit setelah titik perubahan berubah.
- Branch, tag, PR terbuka, dan collaborator terdampak.
- Perlu force push dan koordinasi; dapat merusak pekerjaan orang lain bila dilakukan sembarangan.
- Reflog dan object lokal masih menyimpan commit lama sampai GC/cleanup.
- Repository dengan banyak tag upstream seperti ini sebaiknya tidak di-rewrite secara membabi buta.

### 6.3 Backup wajib sebelum tindakan apa pun

Belum saya jalankan. Prosedur yang disarankan:

```bash
git bundle create /tmp/kerjasela-backup.bundle --all
git clone --mirror <url-project> /tmp/kerjasela-mirror-backup.git
git branch -a --no-color > /tmp/kerjasela-branches.txt
git tag --list > /tmp/kerjasela-tags.txt
```

Simpan backup secara terenkripsi. Jangan membuang backup sampai verifikasi selesai.

### 6.4 Prosedur yang disarankan (TIDAK dijalankan)

Opsi paling aman untuk kasus ini:

1. Rotasi kredensial DB terlebih dahulu.
2. Konfirmasi visibility repository, collaborator, fork, dan clone yang ada.
3. Bekukan push ke `rizandi` selama proses.
4. Pilih salah satu:
   - **Opsi A — clean history baru:** ekspor working tree bersih ke repository/project history baru, verifikasi, lalu alihkan collaborator. Cocok jika history upstream Laravel tidak perlu dipertahankan.
   - **Opsi B — rewrite project-only:** gunakan `git filter-repo` untuk menghapus blob `test_db.php` lama dari ref project, lalu force push hanya ke `rizandi`. Jangan menyentuh `origin`.
5. Minta semua collaborator melakukan re-clone, bukan pull biasa.
6. Verifikasi ulang dengan scan redacted.
7. Bila repo public/forked, ajukan penghapusan cached commit ke GitHub Support; fork pihak lain tetap perlu tindakan terpisah.

Tidak ada rewrite history, force push, penghapusan branch, penghapusan remote, atau penghapusan tag yang dilakukan.

---

## 7. Fase 4 — Prevention yang diterapkan

Perubahan sengaja dibuat minimal dan tidak mengubah perilaku aplikasi produksi.

| Perubahan | Tujuan |
|---|---|
| `.gitignore`: menambah `.env.*` dengan pengecualian `!.env.example` | Mencegah `.env.local`, `.env.sandbox`, `.env.staging`, dll. ikut ter-commit. |
| `.env.example`: menambah `DEMO_SEED_PASSWORD=` | Mendokumentasikan override demo tanpa nilai secret. |
| `DemoSeeder`: guard `app()->environment('production')` | Mencegah akun dummy dengan password known-value dibuat di Production. |
| `DemoSeeder`: password dari `env('DEMO_SEED_PASSWORD', ...)` | Mengurangi hardcode kredensial pada source. |
| `scripts/scan-secrets.sh` | Secret scan lokal, redacted, tanpa layanan pihak ketiga. |
| `.githooks/pre-commit` | Hook opsional; **belum diaktifkan**. |

Tool tersistem `gitleaks`, `trufflehog`, `detect-secrets`, dan `git-secrets` tidak tersedia. Tidak ada tool pihak ketiga yang dipanggil dan tidak ada repository dikirim ke layanan eksternal.

Cara mengaktifkan hook bila diinginkan:

```bash
git config core.hooksPath .githooks
```

Saya tidak menjalankan perintah itu agar konfigurasi Git lokal tidak berubah tanpa keputusan user.

---

## 8. Fase 5 — Verification

### 8.1 Secret scan

Perintah:

```bash
./scripts/scan-secrets.sh
```

Hasil redacted:

```text
[INFO] .env:<line>: MIDTRANS_KEY <redacted>
[INFO] .env:<line>: MIDTRANS_KEY <redacted>
CREDENTIAL_SCAN: PASS
```

Keterangan: dua entri `[INFO]` berasal dari `.env` lokal yang memang diabaikan Git. Tidak blocking, tidak dicetak nilainya, dan tidak dipakai dalam verifikasi.

False positive yang ditinjau secara redacted: dokumentasi skill cloud, assignment variabel konfigurasi, setter SDK Midtrans, dan docblock kontrak. Tidak mengandung kredensial nyata.

### 8.2 Working tree dan staged

```text
git diff --cached --name-only        → kosong
git ls-files .env                   → tidak ada
git ls-files .env.example           → ada
git check-ignore .env               → ignored
```

### 8.3 Test dan lint

```text
php -l database/seeders/DemoSeeder.php → PASS
Unit suite                            → PASS, 33 tests, 33 passed, 76 assertions
Feature PaymentFundFlowTest           → PASS, 30 tests, 30 passed, 130 assertions
```

Perubahan prevention tidak merusak test.

### 8.4 Batasan verifikasi

- Tidak ada koneksi ke database production.
- Tidak ada rotasi otomatis.
- Tidak ada transaksi Midtrans.
- Tidak ada commit/push/deploy/migration.
- Tidak ada perubahan remote atau history.

---

## 9. Next step paling aman

1. **Rotasi kredensial DB lama melalui panel hosting/user database administrator.** Ini prioritas utama dan tidak dapat saya lakukan.
2. Konfirmasi apakah repository project `rizandi` public/private, siapa collaborator-nya, dan apakah ada fork/clone lama.
3. Putuskan antara rotasi + monitoring atau history cleanup dengan prosedur backup/koordinasi pada bagian 6.
4. Aktifkan pre-commit hook hanya bila user setuju.
5. Setelah kredensial Sandbox diisi lokal dan webhook Sandbox dikonfigurasi, lanjutkan Midtrans Sandbox Integration Verification seperti `docs/MIDTRANS_SANDBOX_VERIFICATION.md`.

Status keamanan saat ini: **kredensial DB lama masih harus dianggap valid/exposed sampai user melakukan rotasi manual.**
