# Midtrans Sandbox Integration Verification — KerjaSela

Tanggal: 2026-11-29

Status: **Audit readiness selesai. Guard konfigurasi, signature secret support, dan test lokal PASS. Transaksi provider Midtrans Sandbox BELUM dijalankan. Integrasi dinyatakan BELUM VERIFIED.**

Dokumen ini sengaja tidak memuat secret, kredensial, nomor kartu, atau nilai produksi. Semua nilai sensitif harus diisi lokal oleh pemilik akun dan tidak dibagikan ke chat, log, report, test output, atau repository.

---

## 1. Ruang lingkup dan batasan

### Sudah dilakukan

- Audit codebase, konfigurasi, Snap creation, webhook route/controller, Status API, refund service, order service, event audit, schema, dan test environment.
- Pemeriksaan dokumentasi resmi Midtrans untuk endpoint Sandbox/Production, Access Keys, Signature Secret Key (berlaku 28 Oct 2026), dan idempotensi `refund_key`.
- Guard Midtrans fail-closed berbasis `MIDTRANS_ENVIRONMENT`, bukan `APP_ENV`.
- Dukungan `MIDTRANS_SIGNATURE_SECRET_KEY` dan `MIDTRANS_LEGACY_SIGNATURE_SECRET_KEY` untuk verifikasi notifikasi.
- Isolasi test DB `database/testing.sqlite`, bukan DB development/production.
- Test lokal dengan `FakePaymentGateway` untuk payment, webhook, refund, retry, recovery, dan preflight.
- PHP lint, unit test, dan feature test terakhir: semua PASS.

### Belum dilakukan

- Transaksi Snap sungguhan ke Midtrans Sandbox.
- Webhook sungguhan dari Midtrans Sandbox.
- Status API sungguhan untuk konfirmasi settlement/refund.
- Refund sungguhan di Midtrans Sandbox.
- Verifikasi saldo/refund di Midtrans Sandbox Dashboard.
- Konfigurasi webhook URL di Sandbox Dashboard.
- Deploy, migration pada DB development/production, commit, push, merge, atau aksi finansial nyata.

Keputusan saat ini: **BELUM VERIFIED**. Test lokal tidak dapat menggantikan pembuktian provider.

---

## 2. Arsitektur sandbox

### 2.1 Komponen

| Komponen | File | Peran |
|---|---|---|
| Environment guard | `app/Support/MidtransEnvironment.php` | Memvalidasi environment, prefix key, legacy flag, dan flag production. Fail-closed. |
| Konfigurasi | `config/services.php` | Membaca env var Midtrans, signature secrets, finish URL, dan base URL untuk dokumentasi/assertion. |
| Gateway | `app/Services/Payments/MidtransGateway.php` | Snap create, Status API, refund Core API, verifikasi signature. Menolak panggilan sebelum konfigurasi valid. |
| Payment service | `app/Services/PaymentService.php` | Buat/reuse payment, webhook idempoten, validasi amount, `syncStatus`, verifikasi refund via Status API. |
| Refund service | `app/Services/RefundService.php` | Preflight → klaim → refund di luar DB transaction → konfirmasi/gagal/recovery dengan `refund_key` stabil. |
| Refund proof | `app/Services/Payments/RefundProof.php` | Satu-satunya pembaca canonical `refund_key`; mencocokkan bukti Status API/refund. |
| Order service | `app/Services/OrderService.php` | Preflight cancellation, gate start, transisi order, proteksi wallet. |
| Webhook | `routes/api.php`, `MidtransWebhookController.php` | `POST /api/v1/webhooks/midtrans`, throttle `60,1`, tanpa auth, signature wajib. |
| Test double | `tests/Doubles/FakePaymentGateway.php` | Simulasi gateway lokal. Tidak melakukan request ke provider. |
| Test DB | `phpunit.xml`, `database/testing.sqlite` | DB SQLite terpisah untuk PHPUnit. |
| Helper manual | `test_mid.php`, `test_db.php` | Smoke helper sandbox-only dan diagnostic DB env-driven; keduanya tanpa kredensial hardcoded. |

### 2.2 Alur utama

```text
Client
  → POST /api/v1/orders/{order}/payment
  → PaymentService::createForOrder()
  → MidtransEnvironment::assertReady()
  → Snap::createTransaction()
  → redirect_url / token disimpan di payments.payload

Midtrans Sandbox
  → POST /api/v1/webhooks/midtrans
  → verifySignature()
  → PaymentService::handleNotification()
  → untuk refund: fetchStatus() server-to-server
  → payment/order berubah hanya setelah bukti terverifikasi

Frontend / polling
  → GET /api/v1/orders/{order}/payment
  → PaymentService::syncStatus()
  → Status API dipanggil untuk payment pending bila webhook belum sampai

Client
  → POST /api/v1/orders/{order}/cancel
  → RefundService::cancelBeforeWork()
  → preflight → klaim refund → Transaction::refund() → Status API proof
  → payment refunded, order cancelled, Tasker tidak dikredit
```

### 2.3 Endpoint provider

| Environment | Base URL | Sumber keputusan |
|---|---|---|
| Sandbox | `https://api.sandbox.midtrans.com` | `MIDTRANS_ENVIRONMENT=sandbox` tervalidasi |
| Production | `https://api.midtrans.com` | `MIDTRANS_ENVIRONMENT=production` + `MIDTRANS_ALLOW_PRODUCTION=true` |

Kode tidak menebak environment dari `APP_ENV`. SDK Midtrans menerima `MidtransConfig::$isProduction` hanya setelah guard lulus.

---

## 3. Konfigurasi yang dibutuhkan

Semua nilai di bawah diisi lokal. Template tersedia di `.env.example`.

| Variable | Wajib untuk sandbox | Aturan |
|---|---|---|
| `MIDTRANS_ENVIRONMENT` | Ya | Harus eksplisit `sandbox` atau `production`. Kosong/tidak dikenal = gagal. |
| `MIDTRANS_SERVER_KEY` | Ya | Harus berprefix `SB-Mid-server-`. Key Production ditolak saat environment `sandbox`. |
| `MIDTRANS_CLIENT_KEY` | Ya | Harus berprefix `SB-Mid-client-`. |
| `MIDTRANS_SIGNATURE_SECRET_KEY` | Ya untuk notifikasi baru | Sejak 28 Oct 2026 notifikasi HTTP ditandatangani dengan Signature Secret Key. Dipakai dalam SHA512 `order_id + status_code + gross_amount + secret`. |
| `MIDTRANS_LEGACY_SIGNATURE_SECRET_KEY` | Tidak | Hanya untuk rotasi; notifikasi lama yang masih memakai secret lama tetap diterima selama secret lama terpasang. |
| `MIDTRANS_ALLOW_PRODUCTION` | Tidak | Harus `false` untuk sandbox. Production mensyaratkan `true` secara eksplisit. |
| `MIDTRANS_IS_PRODUCTION` | Tidak | Deprecated. Jika diisi, nilainya harus konsisten dengan `MIDTRANS_ENVIRONMENT`. Sebaiknya dihapus. |
| `MIDTRANS_FINISH_URL` | Tidak | URL frontend setelah checkout selesai. Default `http://localhost:5173/orders`. |
| `PAYMENT_SIMULATION`, `PAYMENT_SIMULATION_ENABLED` | Ya, `false` | Untuk verifikasi provider sungguhan, simulasi harus mati. |

Catatan: bila `MIDTRANS_SIGNATURE_SECRET_KEY` kosong, verifier melakukan fallback ke Server Key sebagai jalur legacy. Untuk akun yang sudah memiliki Signature Secret Key, fallback ini tidak boleh dijadikan andalan.

---

## 4. Cara menyiapkan sandbox secara lokal

### 4.1 Isi kredensial

1. Pastikan `.env` lokal memiliki blok seperti `.env.example`.
2. Buka Midtrans Dashboard, pastikan environment switcher berada di **Sandbox**, lalu buka **Settings → Access Keys**.
3. Isi variable pada bagian sebelumnya dengan kredensial Sandbox.
4. Jangan menempelkan kredensial ke chat, issue, commit, screenshot, log, atau dokumen ini.
5. Jangan memakai kredensial Production yang mungkin sudah ada di `.env` lokal. Guard akan menolaknya untuk sandbox.

### 4.2 Validasi tanpa menampilkan secret

```bash
php artisan tinker --execute="echo App\\Support\\MidtransEnvironment::validationError() ?? 'CONFIG_OK', PHP_EOL;"
php artisan tinker --execute="echo App\\Support\\MidtransEnvironment::apiBaseUrl(), PHP_EOL;"
```

Ekspektasi:

```text
CONFIG_OK
https://api.sandbox.midtrans.com
```

Jika keluaran bukan itu, hentikan verifikasi dan perbaiki konfigurasi. Jangan mengubah guard agar lolos.

### 4.3 Isolasi database

Gunakan database sandbox/test yang benar-benar terpisah dari development dan production. Jangan menjalankan migration pada DB development/production.

Contoh hanya untuk DB sandbox lokal berbasis file SQLite:

```bash
APP_ENV=local \
DB_CONNECTION=sqlite \
DB_DATABASE=/var/www/html/firstbusiness/database/sandbox.sqlite \
php artisan migrate --force --no-interaction
```

Pastikan variabel `DB_*` di baris perintah benar-benar mengarah ke file sandbox. Jangan mengandalkan DB default di `.env` jika `.env` tersebut terhubung ke database lain.

PHPUnit sudah menggunakan `database/testing.sqlite` melalui `phpunit.xml`, bukan DB development/production.

### 4.4 Jalankan server dan webhook

```bash
php artisan serve --host=127.0.0.1 --port=8082
```

Webhook Midtrans harus dapat menjangkau server. Untuk lokal, expose port tersebut melalui tunnel HTTPS, lalu di **Midtrans Sandbox Dashboard** daftarkan URL:

```text
https://<public-host>/api/v1/webhooks/midtrans
```

Langkah dashboard ini masih menunggu user. Pastikan tidak mengubah webhook di environment Production.

### 4.5 Helper manual

`test_mid.php` hanya sandbox. Helper akan berhenti lebih awal dengan `SANDBOX_ONLY` atau `CONFIG_INVALID` sebelum membuat transaksi bila konfigurasi tidak aman. Helper ini tetap memakai DB yang aktif pada environment saat dijalankan, jadi hanya boleh dipakai setelah DB sandbox terverifikasi.

`test_db.php` sudah env-driven dan akan mencetak `DISABLED` kecuali variabel diagnostic eksplisit diisi. Tidak ada kredensial DB hardcoded lagi di working tree.

---

## 5. Alur test payment

1. Siapkan order dengan status `created` dan payment belum ada atau masih `pending` di DB sandbox.
2. Sebagai Client, panggil:

   ```text
   POST /api/v1/orders/{order}/payment
   ```

3. Ekspektasi respons `201` dengan `data.redirect_url` dan/atau `data.token`.
4. Buka checkout URL Sandbox di browser. Bayar memakai metode yang tersedia di Sandbox Dashboard. Jangan memakai kartu atau akun pembayaran nyata.
5. Midtrans mengirim webhook ke `POST /api/v1/webhooks/midtrans`.
6. Periksa:
   - signature diterima;
   - `payment_events` tercatat dengan `processed_at` terisi untuk notifikasi sukses;
   - `payments.status = paid`;
   - `orders.status = paid`;
   - `payments.amount = job_price + 2000`;
   - Tasker belum bisa mengeksekusi `POST /api/v1/orders/{order}/start` sebelum pembayaran memenuhi syarat.
7. Bila webhook lokal belum sampai, panggil:

   ```text
   GET /api/v1/orders/{order}/payment
   ```

   Endpoint ini memanggil `syncStatus()` → Status API untuk payment `pending`. Jangan mengubah status manual di database.
8. Verifikasi di Sandbox Dashboard bahwa transaksi berstatus settled sesuai status lokal.

---

## 6. Alur test refund

1. Pastikan order sudah `paid`, Tasker belum memulai (`started_at = null`), dan aktor pembatal adalah Client pemilik order.
2. Panggil:

   ```text
   POST /api/v1/orders/{order}/cancel
   ```

   dengan alasan pembatalan.
3. Ekspektasi sukses:
   - `payments.status = refunded`;
   - `orders.status = cancelled`;
   - refund amount = `payments.amount` = `job_price + Rp2.000`;
   - `payload.refund.refund_key` identik dengan `refund_key` yang dikirim ke gateway;
   - hanya ada satu refund sungguhan untuk transaksi tersebut;
   - bukti Refund API/Status API cocok sebelum status lokal berubah;
   - tidak ada `wallet_transactions` untuk order tersebut;
   - Client melihat status refund yang jelas dari backend.
4. Untuk GoPay Static QRIS, target refund memakai `transaction_id` bila tersedia; jika tidak, aplikasi memakai `gateway_reference`/order id.
5. Jika gateway gagal atau response ambigu:
   - status tetap `refund_pending`;
   - order tetap `paid`;
   - attempt/event refund dicatat;
   - retry memakai endpoint yang sama dan `refund_key` yang sama;
   - retry pertama mengecek Status API lebih dulu agar tidak mengirim refund kedua bila gateway sudah memproses.
6. Verifikasi di Sandbox Dashboard bahwa refund terlihat dengan nominal penuh dan kunci yang sama.
7. Jangan mengklaim refund berhasil hanya karena request refund dikirim.

Kebijakan yang dipakai: pembatalan sebelum Tasker mulai menghasilkan full refund termasuk platform fee Rp2.000. KerjaSela menanggung biaya gateway yang tidak dapat dikembalikan. Tidak ada kebijakan refund setelah pekerjaan dimulai yang dibuat dalam milestone ini.

---

## 7. Test matrix

### 7.1 Sudah diverifikasi lokal — simulated, bukan provider

| ID | Skenario | Mode | Expected | Hasil |
|---|---|---|---|---|
| LOC-01 | Guard environment/key/legacy flag/signature | Unit | Fail-closed, prefix Sandbox benar, endpoint Sandbox, secret signature menang | **PASS** |
| LOC-02 | Fee snapshot Rp2.000 dan reuse payment pending | Feature | Amount Rp102.000 untuk job Rp100.000, satu transaksi gateway | **PASS** |
| LOC-03 | Webhook duplikat | Feature | Idempoten, satu event, tidak kredit wallet | **PASS** |
| LOC-04 | Webhook nominal salah | Feature | Ditolak 422, status tidak berubah, event tidak diproses | **PASS** |
| LOC-05 | Webhook `order_id` tidak dikenal | Feature | Ditolak 404, tanpa `payment_events` | **PASS** |
| LOC-06 | Late settlement pada payment expired | Feature | Tidak menghidupkan payment | **PASS** |
| LOC-07 | Kredit Tasker sekali saat selesai | Feature | Satu wallet credit dengan entitlement penuh | **PASS** |
| LOC-08 | Refund penuh pre-work termasuk fee | Feature | Rp102.000 refund, Tasker tidak dikredit, payment `refunded` | **PASS** |
| LOC-09 | Worker cancel dan cancel setelah Tasker mulai | Feature | Ditolak | **PASS** |
| LOC-10 | Gateway refund gagal | Feature | `refund_pending`, failure audit, order tetap `paid` | **PASS** |
| LOC-11 | Webhook refund duplikat / partial | Feature | Duplikat idempoten; partial ditolak | **PASS** |
| LOC-12 | Refund webhook tanpa proof / amount salah / transaction mismatch / key mismatch | Feature | Ditolak, status tidak berubah, audit `stage=verification` | **PASS** |
| LOC-13 | Status API timeout | Feature | Diaudit, tidak menandai `refunded` | **PASS** |
| LOC-14 | Retry memakai `refund_key` sama | Feature | Tidak ada refund kedua | **PASS** |
| LOC-15 | Response ambigu / 2007 | Feature | Status API dicek dulu, bukan bukti sukses | **PASS** |
| LOC-16 | Gateway sukses, konfirmasi lokal gagal | Feature | Recovery trail, retry tanpa refund kedua | **PASS** |
| LOC-17 | Preflight gagal: unpaid, in-flight, payment lain, snapshot inconsistent | Feature | Gateway tidak dipanggil | **PASS** |
| LOC-18 | Empty/canonical `refund_key` | Feature + Unit | Kunci kosong ditolak; canonical key dipakai konsisten | **PASS** |

Semua baris LOC memakai `FakePaymentGateway`. Tidak ada request ke Midtrans, refund sungguhan, payout, atau transaksi finansial nyata.

### 7.2 Provider sandbox — belum dijalankan

| ID | Skenario | Mode | Expected | Hasil |
|---|---|---|---|---|
| SB-01 | Buat Snap token/URL dengan Sandbox key | Provider | Token/URL Sandbox diterima backend | **NOT TESTED** |
| SB-02 | Buka checkout dan bayar dengan metode Sandbox | Provider | Transaksi settled di Sandbox | **NOT TESTED** |
| SB-03 | Webhook settlement valid | Provider | Signature lolos, payment/order `paid` | **NOT TESTED** |
| SB-04 | Webhook duplikat/replay dari Sandbox | Provider | Tidak ada efek samping kedua | **NOT TESTED** |
| SB-05 | Webhook dimodifikasi (amount/order id) | Provider/lokal terkontrol | Ditolak, audit gagal, status aman | **NOT TESTED** |
| SB-06 | Payment belum settled lalu Status API | Provider | Status lokal tidak berubah sebelum syarat terpenuhi | **NOT TESTED** |
| SB-07 | Cancel pre-work dengan refund penuh | Provider | Refund Rp job + Rp2.000, status final benar | **NOT TESTED** |
| SB-08 | Konfirmasi refund via Status API | Provider | `refunded`/`cancelled` hanya setelah bukti provider | **NOT TESTED** |
| SB-09 | Retry setelah response ambigu/duplicate refund | Provider | `refund_key` sama, tanpa refund kedua | **NOT TESTED** |
| SB-10 | Refund timeout then recover | Provider | `refund_pending` aman, retry memakai bukti Status API | **NOT TESTED** |
| SB-11 | GoPay Static QRIS target `transaction_id` | Provider | Refund dikirim ke target yang benar | **NOT TESTED** |
| SB-12 | Verifikasi saldo/refund di Sandbox Dashboard | Manual | Cocok dengan status lokal | **NOT TESTED** |

Baris SB wajib tetap **NOT TESTED** sampai eksekusi provider sungguhan berhasil.

---

## 8. Hasil lint dan test terakhir

```text
PHP lint (8 file yang disentuh)                  → PASS
Unit suite                                       → PASS, 33 tests, 33 passed, 76 assertions
Feature PaymentFundFlowTest                      → PASS, 30 tests, 30 passed, 130 assertions
Provider Midtrans Sandbox                        → NOT TESTED
Status integrasi                                 → BELUM VERIFIED
```

Perintah feature test memakai extension SQLite yang dimuat per-process karena `pdo_sqlite` belum terpasang sistem-wide:

```bash
php -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/sqlite3.so \
    -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/pdo_sqlite.so \
    vendor/bin/phpunit --filter PaymentFundFlowTest
```

Perintah unit test:

```bash
php vendor/bin/phpunit --testsuite Unit
```

Catatan jujur: sebelum penambahan skenario LOC-05, satu feature test pernah gagal sekali karena urutan `order_status_history` terbaca `[Cancelled, Paid]` bukan `[Paid, Cancelled]`. Eksekusi test tunggal dan rerun suite berikutnya PASS. Tidak ada assertion yang dilonggarkan atau test yang dihapus. Urutan riwayat status perlu dipantau di CI.

---

## 9. Known issues dan tindak lanjut

| ID | Kondisi | Dampak | Tindak lanjut |
|---|---|---|---|
| K-01 | Kredensial Sandbox belum diisi dan webhook belum dikonfigurasi | Eksekusi provider tidak mungkin | User mengisi `.env` lokal dan webhook Sandbox Dashboard |
| K-02 | `.env` lokal terdeteksi memuat kredensial berprefix Production | Guard menolak environment Sandbox; tidak dipakai dalam verifikasi ini | User mengganti dengan kredensial Sandbox; rotasi kredensial yang pernah terekspos |
| K-03 | Kredensial DB lama pernah hardcoded di `test_db.php` | Masih ada di Git history walaupun sudah dihapus dari working tree | Rotasi manual dan/atau bersihkan history di luar task ini |
| K-04 | `pdo_sqlite` tidak terpasang permanen | Feature test bergantung pada extension user-local | Pasang `php8.3-sqlite3` di image server/CI |
| K-05 | Flake urutan `order_status_history` sekali terlihat | Potensi test tidak stabil di CI | Pantau; perbaiki deterministic ordering/fixture bila terulang tanpa melonggarkan assertion |
| K-06 | Gateway create payment masih dipanggil di dalam DB lock | Provider lambat dapat memperpanjang lock | Evaluasi outbox/`processing` state terpisah dari milestone ini |
| K-07 | `refund_key` sama hanya berlaku sekitar 7 hari di Midtrans | Retry setelah jendela tersebut tidak boleh otomatis membuat key baru | Tentukan prosedur manual/out-of-band sebelum retry lintas 7 hari |
| K-08 | Field refund pada webhook tidak tercakup signature Midtrans | Payload termodifikasi bisa tampak valid | Signature wajib + Status API server-to-server sebelum `refunded` |
| K-09 | Belum ada reconciler untuk `in_flight` stale | Proses mati setelah klaim bisa menunggu TTL 10 menit | Retry setelah TTL dengan kunci sama; tambah worker/alert terpisah |

---

## 10. Recovery procedure

### Konfigurasi invalid

1. Hentikan pengujian.
2. Jalankan validasi `MidtransEnvironment` seperti bagian 4.2.
3. Perbaiki environment/key/signature secret lokal.
4. Jangan menonaktifkan guard atau memakai Production key untuk Sandbox.

### Payment `pending` tanpa webhook

1. Panggil `GET /api/v1/orders/{order}/payment` untuk `syncStatus()`.
2. Periksa Status API Sandbox melalui dashboard.
3. Jangan mengubah `payments.status` manual.
4. Jika webhook URL salah, perbaiki di Sandbox Dashboard lalu kirim ulang notifikasi dari dashboard jika tersedia.

### Webhook ditolak 403

1. Pastikan webhook berasal dari environment Sandbox.
2. Pastikan `MIDTRANS_SIGNATURE_SECRET_KEY` Sandbox terisi.
3. Bila sedang rotasi, pasang secret lama di `MIDTRANS_LEGACY_SIGNATURE_SECRET_KEY` sementara.
4. Jangan mencocokkan signature memakai Production key.

### Refund `refund_pending` / 502

1. Baca `payments.payload.refund` dan `payment_events` tanpa menampilkan secret.
2. Cek Status API/dashboard Sandbox apakah refund sudah tercatat dengan `refund_key` lokal.
3. Retry `POST /api/v1/orders/{order}/cancel` memakai `refund_key` yang sama.
4. Jika gateway sudah sukses tetapi konfirmasi lokal gagal, retry akan mengambil bukti Status API tanpa refund call baru.
5. Jika `in_flight` masih aktif, tunggu hingga TTL 10 menit berlalu sebelum retry.
6. Jika sudah melewati ~7 hari, gunakan prosedur manual; jangan rotasi otomatis.

### Refund duplikat

1. Jangan membuat `refund_key` baru.
2. Cek Status API dengan kunci lama.
3. Jika provider mencatat refund yang sama, konfirmasi lokal memakai bukti tersebut.
4. Audit attempt tetap dipertahankan.

---

## 11. Cara memastikan tidak memakai production

- `MIDTRANS_ENVIRONMENT=sandbox` harus eksplisit; `APP_ENV` bukan proteksi.
- `MidtransEnvironment::apiBaseUrl()` harus mengembalikan `https://api.sandbox.midtrans.com`.
- Server key harus berprefix Sandbox dan client key harus berprefix Sandbox.
- Mode Production memerlukan `MIDTRANS_ALLOW_PRODUCTION=true` dan key Production; keduanya tidak boleh ada saat verifikasi Sandbox.
- Environment switcher di Midtrans Dashboard harus berada di Sandbox, termasuk halaman Access Keys dan webhook.
- Webhook yang dikonfigurasi adalah URL Sandbox, bukan Production dashboard.
- `PAYMENT_SIMULATION` dan `PAYMENT_SIMULATION_ENABLED` bernilai `false` saat menguji provider Sungguhan.
- DB yang dipakai adalah DB sandbox/test terpisah; jangan pakai DB development/production.
- `test_mid.php` akan menolak bila environment bukan Sandbox atau konfigurasi invalid.
- Tidak ada secret yang boleh muncul di log, test output, report, screenshot, atau dokumen ini.

---

## 12. Checklist sebelum nantinya pindah ke production

Tidak boleh dilakukan dalam milestone ini. Checklist ini hanya untuk persetujuan masa depan.

- [ ] Semua baris `SB-01` sampai `SB-12` berubah menjadi **PASS** dengan bukti Sandbox.
- [ ] Webhook Sandbox aktif dan signature secret Sandbox terpasang.
- [ ] Payment, webhook, Status API, cancel/refund, retry, dan recovery diverifikasi dengan DB terpisah.
- [ ] Tidak ada status lokal yang diubah manual untuk membuat test lulus.
- [ ] Tidak ada secret di Git, log, report, atau dokumentasi.
- [ ] Kredensial yang pernah terekspos sudah dirotasi.
- [ ] `pdo_sqlite` dan test DB tersedia di CI; feature suite stabil berulang kali.
- [ ] Runbook stale `in_flight`, `gateway_confirmed_local_failed`, dan batas 7 hari `refund_key` disetujui.
- [ ] Monitoring untuk webhook gagal, `stage=verification`, 409/422/502 refund tersedia.
- [ ] Keputusan tertulis untuk mengaktifkan `MIDTRANS_ENVIRONMENT=production` dan `MIDTRANS_ALLOW_PRODUCTION=true` dengan perubahan kredensial terkontrol.

---

## 13. Keputusan akhir saat ini

**Midtrans Sandbox Integration Verification: BELUM VERIFIED.**

Yang sudah kuat: guard konfigurasi, fail-closed production protection, signature secret support, fund flow lokal, refund proof, retry/recovery lokal, dan isolasi test DB.

Yang masih menentukan status akhir: transaksi Sandbox sungguhan, webhook sungguhan, Status API sungguhan, refund sungguhan, dan verifikasi provider di Sandbox Dashboard.

Langkah berikutnya tinggal menunggu user:
1. Mengisi kredensial **Sandbox** secara lokal tanpa membagikannya.
2. Menyiapkan URL webhook publik dan mendaftarkannya di **Midtrans Sandbox Dashboard**.
3. Memberi tahu bahwa lingkungan Sandbox siap agar eksekusi provider dapat dimulai dan hasilnya dicatat jujur di dokumen ini.
