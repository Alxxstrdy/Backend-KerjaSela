# Fund Flow & Payment Hardening Audit — KerjaSela

Tanggal: 2026-11-29
Status: **REF-01/REF-02/REF-03 sudah diremediasi di level kode, diverifikasi dengan 26 unit test dan 29 feature test `PaymentFundFlowTest` pada SQLite test DB terisolasi (29/29 PASS). Integrasi Midtrans/refund sungguhan BELUM terverifikasi. STAGING BELUM READY.**
Repositori: backend `firstbusiness`, frontend `firstbusiness-frontend`

Dokumen ini mencatat audit dan remediasi alur Payment, Fund Flow, Wallet Integrity, Refund, Cancellation, Status Consistency, Fee Model, serta idempotensi/race condition. Semua perubahan lokal dipertahankan. Tidak ada commit, push, merge, deploy, migration/seed pada DB development/production, akses production DB, refund, payout, atau transaksi finansial nyata yang dilakukan. Migration hanya dijalankan pada SQLite test DB terisolasi.

---

## 1. Ringkasan eksekutif

Temuan sebelum remediasi:

1. Fee platform berupa 5% dari harga job dan dipotong dari pendapatan Tasker; Client hanya membayar `agreed_price`.
2. `payments.amount` disamakan dengan `agreed_price`, tanpa breakdown/fee snapshot yang lengkap, dan nominal webhook tidak divalidasi ketat.
3. `PaymentEvent.processed_at` ditulis sebelum validasi amount, sehingga notifikasi nominal salah bisa hilang permanen.
4. Tidak ada state machine payment: `expired`/`failed` bisa hidup lagi; status `refunded` bisa muncul hanya dengan mengubah status.
5. Pembatalan order diizinkan setelah pembayaran dan lock order saja, berisiko race dengan webhook.
6. Error kredit wallet saat approval ditelan, sehingga order bisa `completed` tanpa dana Tasker.
7. Frontend menampilkan angka lama dan tidak punya konsep breakdown backend.
8. **Refund tidak tersedia**: tidak ada method refund di gateway contract, tidak ada pemanggilan Midtrans refund API, event `refund` hanya memetakan status, dan `OrderPolicy::cancel()` mengizinkan Tasker.

Setelah remediasi:

- Fee flat **Rp2.000** dibayar Client; Tasker menerima **100% `agreed_price`**.
- Backend satu-satunya sumber perhitungan dan snapshot fee.
- Webhook/polling memakai idempotensi, validasi amount exact, dan transisi status yang ketat.
- Refund penuh pre-work diimplementasikan dengan `refund_pending`, kunci refund stabil, lock singkat, dan audit attempt.
- `paid → cancelled` hanya terjadi setelah payment berstatus `refunded` dikonfirmasi gateway.
- Tasker tidak dikredit sebelum `completed`, dan tidak ada kredit sama sekali untuk order yang di-refund.
- Frontend merender breakdown dan status refund dari backend; tidak menghitung uang sendiri.

---

## 2. Kebijakan refund yang disetujui

Berlaku **hanya untuk pembatalan sebelum Tasker mulai bekerja**:

- Client menerima refund **100% dari total pembayaran**.
- Total termasuk harga pekerjaan **dan** biaya platform Rp2.000.
- KerjaSela menanggung biaya gateway yang tidak dapat dikembalikan.
- Tasker tidak menerima earnings.
- Refund belum dianggap berhasil hanya karena permintaan sudah dikirim; status harus `refunded` setelah gateway mengonfirmasi.

Contoh:

```text
harga pekerjaan       Rp300.000
biaya platform        Rp  2.000
total dibayar Client  Rp302.000
total refund Client   Rp302.000
```

Tidak ada asumsi/kebijakan untuk refund setelah pekerjaan dimulai, partial refund, chargeback, atau multi-payment.

---

## 3. Ruang lingkup dan batasan

### 3.1 In scope

- Perhitungan/snapshot `job_price`, `platform_fee`, `total_payment`, `tasker_entitlement`.
- Pembuatan transaksi Midtrans Snap.
- Webhook Midtrans dan polling status.
- State machine `Payment` dan `Order`.
- Pembatalan order unpaid dan paid pre-work.
- Refund penuh via Midtrans Core API.
- Idempotensi, lock, dan urutan akuisisi lock.
- Wallet credit Tasker saat order selesai.
- Kontrak API dan tampilan frontend.

### 3.2 Out of scope

- Refund setelah Tasker mulai, partial refund, dispute/chargeback.
- Late payment (`expired`/`failed` → paid).
- Settlement/payout/withdrawal.
- Reconcile otomatis laporan bank/Midtrans.
- Webhook produksi dengan kredensial asli.
- Migrasi data historis massal.

### 3.3 Batasan eksekusi aman

- Tidak mengakses atau mengubah production database dan tidak memakai DB development untuk testing.
- Tidak menjalankan migration atau seeder pada DB development/production; migration hanya dijalankan pada file `database/testing.sqlite` yang baru dan terisolasi.
- Tidak mengganti kredensial provider.
- Tidak melakukan refund, payout, pembayaran, atau aksi finansial nyata.
- Test memakai `FakePaymentGateway` dan `DatabaseTransactions`; tidak ada request ke Midtrans.
- Tidak ada commit, push, merge, deploy, penghapusan database/tabel/data/file existing, atau kredensial Midtrans production.

---

## 4. Arsitektur dan sumber kebenaran

### 4.1 Komponen

| Lapisan | File | Peran |
|---|---|---|
| Konfigurasi fee | `config/payment.php` | `payment.platform_fee = 2000`, integer rupiah. |
| Fee authority | `app/Services/FeeService.php` | Menghitung breakdown baru dan membaca snapshot lama. |
| Payment | `app/Services/PaymentService.php` | Buat/reuse transaksi, webhook idempoten, verifikasi refund via Status API sebelum perubahan status, transisi payment. |
| Refund | `app/Services/RefundService.php` | Preflight penuh, klaim refund, call gateway di luar transaction, konfirmasi/gagal, audit attempt dan recovery. |
| Order | `app/Services/OrderService.php` | Preflight cancellation yang dipakai ulang, transisi order, gate cancel pre-work, blokir start saat refund, kredit wallet. |
| Refund proof | `app/Services/Payments/RefundProof.php` | Satu-satunya pembaca `refund_key`, pencocokan bukti Refund/Status API, verifikasi server-to-server. |
| Wallet | `app/Services/WalletService.php` | Kredit sekali per order saat `completed`. |
| Gateway | `app/Services/Payments/MidtransGateway.php` | Snap create, status, verifikasi signature, `Transaction::refund` dengan `refund_key`. |
| API resource | `PaymentResource`, `OrderResource` | Breakdown dan ringkasan refund dari backend. |
| Frontend | `app/orders/[id].tsx`, `types/index.ts` | Render breakdown/status/refund; tidak menghitung uang. |

### 4.2 Model data yang dipakai

Tidak ada migration baru. Schema existing mencukupi:

| Field | Makna |
|---|---|
| `orders.agreed_price` | Harga pekerjaan = `job_price`. |
| `orders.platform_fee` | Snapshot fee order; order lama unpaid direalign saat payment baru dibuat. |
| `payments.amount` | Total yang dibayar Client. Sumber nominal refund. |
| `payments.fee` | Snapshot fee transaksi. |
| `payments.payload.breakdown` | Snapshot lengkap breakdown. |
| `payments.payload.refund` | Status refund, canonical `refund_key`, `target`, `amount`, `attempts`, `in_flight`, error, referensi gateway. Field lama `key` hanya dibaca fallback, tidak ditulis. |
| `payment_events.event_key` | Unique key. Dipakai untuk webhook dan attempt refund. |
| `payment_events.event_type` | `refund` untuk webhook, `refund_attempt` untuk audit lokal. |
| `wallet_transactions.meta` | Breakdown dan `platform_fee_payer = client`. |

### 4.3 Aturan uang

Semua integer rupiah:

```text
job_price          = agreed_job_price
platform_fee       = 2000
total_payment      = job_price + platform_fee
tasker_entitlement = job_price
refund_amount      = payments.amount
```

---

## 5. Alur aktual

### 5.1 Pembuatan order dan payment

1. `OrderService::createFromApplication()` mengunci `job_posts`, cek spot, hitung fee flat, buat order `created`.
2. `POST /orders/{order}/payment` → `PaymentService::createForOrder()`.
3. Order dikunci; payment `pending` yang masih berlaku dipakai ulang.
4. Breakdown dihitung backend, order lama unpaid direalign ke Rp2.000.
5. Payment dibuat dengan `amount = total_payment`, `fee`, dan `payload.breakdown`.
6. Midtrans Snap menerima `gross_amount = payments.amount`; `item_details` memisahkan job dan fee.
7. Jika gateway gagal, payment `failed` dengan error tersimpan.

Catatan residual: create transaction masih memanggil gateway di dalam transaksi DB/order lock. Ini menjaga idempotensi tapi memperpanjang lock saat provider lambat (R-04).

### 5.2 Webhook/polling pembayaran

1. Signature SHA512 diverifikasi `hash_equals` dengan normalisasi case.
2. Payment dicari dari `gateway_reference`; `event_key` di-hash dari field webhook.
3. Event dikunci; duplikat langsung return tanpa efek samping.
4. `gross_amount` harus sama persis dengan `payments.amount`.
5. `applyStatus()` memakai guard transisi; `processed_at` ditulis setelah validasi dan update sukses.
6. `settlement`/`capture` → `paid`, lalu order `created → paid`.

### 5.3 Refund penuh pre-work (baru)

Endpoint: `POST /api/v1/orders/{order}/cancel` (Client/employer saja).

**Fase 1 — klaim (transaksi DB singkat):**

1. Policy `OrderPolicy::cancel()` membatalkan hanya untuk `employer_id`.
2. `RefundService::claim()` mengunci `payments` urutan `id`, lalu `order`.
3. `OrderService::preflightCancellation()` memvalidasi actor = Client, `started_at === null`, status order, dan **semua** payment order. Kegagalan preflight dicatat sebagai `refund_preflight_failed` sebelum gateway dipanggil.
4. Jika tidak ada payment paid/pending-refund:
   - payment `pending` ditolak 409;
   - payment `failed`/`expired`/tanpa payment → order langsung `cancelled` (tanpa refund).
5. Jika ada payment `paid`/`refund_pending`:
   - order harus `paid`;
   - nominal diambil dari `payments.amount` (snapshot);
   - `refund_key` stabil dibuat sekali dan disimpan di `payload.refund.refund_key`; field eksplisit yang kosong ditolak;
   - status payment → `refund_pending`, `in_flight = true`;
   - `PaymentEvent` dengan `event_type = refund_attempt` dibuat dengan `processed_at = null`.

**Fase 2 — gateway (tanpa DB transaction):**

6. `fetchStatus()` dicek lebih dulu dengan `refund_key` yang sama. Jika refund dengan key + nominal yang sama sudah tercatat, langsung dikonfirmasi tanpa request baru.
7. Jika belum, `Transaction::refund(target, [refund_key, amount, reason])` dipanggil.
8. `target` memakai Midtrans `transaction_id` bila tersedia (wajib untuk GoPay Static QRIS), jika tidak ada memakai `gateway_reference`/order id.
9. Respons diterima hanya jika `refund_key` dan `refund_amount` cocok persis dengan klaim serta `status_code = 200`. `2007`/kode lain di luar 200 dianggap ambigu: bukan refund berhasil dan bukan kegagalan permanen.
10. Jika call gagal/duplicate/unconfirmed, status dicek ulang dengan kunci yang sama sebelum kegagalan dicatat. Tidak ada rotasi kunci otomatis.

**Fase 3 — konfirmasi/gagal (transaksi DB singkat):**

11. Sukses: payment → `refunded`, payload refund ditandai `confirmed`, `in_flight = false`, attempt event di-`processed_at`, order `paid → cancelled`.
12. Gagal sebelum konfirmasi gateway: status tetap `refund_pending`, `in_flight = false`, `last_error` dan raw response disimpan; order tetap `paid`. Tidak ada klaim "uang kembali".
13. Jika gateway sudah mengonfirmasi tetapi konfirmasi lokal gagal, `in_flight` dilepaskan dan `last_error` disimpan bersama event `gateway_confirmed_local_failed` agar retry tidak diblokir TTL.
14. Retry memakai endpoint yang sama, kunci refund yang sama, dan attempt/event baru. Jika konfirmasi lokal gagal setelah gateway sukses, retry mengambil bukti dari Status API tanpa refund call baru.

### 5.4 Webhook refund Midtrans (server-to-server verification)

Signature SHA512 **tetap wajib**, tetapi tidak cukup untuk refund. Field `refund_amount`, `refund_key`, dan `refund_chargeback_*` tidak tercakup dalam signature Midtrans (`order_id + status_code + gross_amount + server_key`), sehingga nilai webhook hanya dipakai sebagai pembanding.

Alur aktual:

1. `MidtransWebhookController` memanggil `verifySignature()`; signature invalid ditolak 403.
2. Payment dicari dari `order_id`/`gateway_reference`; event webhook disimpan/dikunci lebih dulu dengan `processed_at = null`. Event duplikat yang sudah diproses langsung return tanpa efek samping.
3. Untuk `transaction_status = refund` atau `partial_refund`, `PaymentService::verifyRefundWithGateway()` memanggil `fetchStatus()` **server-to-server, di luar DB transaction**.
4. `RefundProof::verifyStatus()` baru menerima refund jika Status API membuktikan:
   - `order_id` sama dengan `payments.gateway_reference` (webhook **dan** provider);
   - `transaction_id` provider sama dengan `transaction_id` lokal/webhook bila keduanya tersedia;
   - `refund_amount`/entri `refunds[]` sama persis dengan `payments.amount` (refund penuh);
   - `refund_key` lokal dapat dikorelasi dengan `refund_key` provider/webhook; kunci kosong ditolak;
   - `status_code` 200 dan status provider bukan error/`partial_refund` (2007/ambigu ditolak sebagai bukti).
5. `partial_refund` ditolak 422. Nominal webhook yang tidak sama dengan tagihan ditolak 422. Order/transaksi/key yang tidak cocok ditolak 409.
6. Status lokal `paid`/`refund_pending → refunded` hanya ditulis setelah verifikasi provider berhasil, di transaksi singkat. Order `paid → cancelled` terjadi di transaksi yang sama. Jika `started_at !== null` atau order sudah melewati `paid`, perubahan ditolak 409.
7. Kegagalan verifikasi atau apply diaudit pada event yang sama: `outcome = failed`, `stage = verification` atau `apply`, `error`, dan konteks provider. `processed_at` tetap null agar provider/local retry dapat memproses ulang secara idempoten. Status payment/order tidak berubah.

`event_key` refund menyertakan `refund_key`; oleh karena itu webhook duplikat dengan kunci sama tidak pernah mengubah status dua kali, sedangkan refund baru dengan kunci berbeda tetap tercatat sebagai event terpisah.

### 5.5 Start Tasker dan wallet

- `OrderService::transition(..., InProgress, ...)` menolak jika payment `refund_pending`/`refunded`.
- `allowedActions()` menyembunyikan `start` saat refund aktif; `cancel` tetap tersedia untuk Client sebagai retry.
- Kredit wallet hanya saat `completed`, sekali per order, dari `taskerEntitlementForOrder()`.
- Order yang di-refund tidak pernah mencapai `completed`, jadi tidak ada kredit Tasker.

---

## 6. Matriks status

### 6.1 Payment

| Dari | Target diizinkan | Catatan |
|---|---|---|
| `pending` | `pending`, `paid`, `expired`, `failed` | Late payment tetap diblokir. |
| `paid` | `refund_pending`, `refunded` | `refunded` langsung hanya dari webhook gateway terverifikasi. |
| `refund_pending` | `refunded` | Tidak balik ke `paid` otomatis; retry mempertahankan status ini. |
| `refunded` | terminal | Refund ganda diblokir. |
| `expired` | terminal | Tidak bisa dihidupkan. |
| `failed` | terminal | Tidak bisa dihidupkan. |

`isFinal()` bernilai true hanya untuk `refunded`, `expired`, `failed`. `paid` tidak final karena bisa masuk refund.

### 6.2 Order

| Dari | Target diizinkan | Gate tambahan |
|---|---|---|
| `created` | `paid`, `cancelled` | Cancel unpaid menolak payment `pending`/`paid`/`refund_pending`. |
| `paid` | `in_progress`, `cancelled` | Cancel hanya jika payment `refunded`; start ditolak saat refund. |
| `in_progress` | `submitted` | Cancel/refund pre-work ditolak. |
| `submitted` | `completed`, `in_progress` | Di luar kebijakan refund. |
| `completed` | terminal | Wallet sudah dikredit sekali. |
| `cancelled` | terminal | Timeout. |

### 6.3 Urutan lock

| Operasi | Urutan kunci |
|---|---|
| Buat payment | `order` → cek/insert payment → gateway (residual, lihat R-04). |
| Webhook paid/refund | `payment_event` → `payment` → `order`. |
| Klaim refund | semua `payment` → `order` → `payment_event`. |
| Konfirmasi/gagal refund | `payment` → `order` → `payment_event`. |
| Cancel unpaid | semua `payment` → `order`. |
| Approval | `order` → wallet row, atomik. |

---

## 7. Kegagalan dan retry

| Skenario | Status lokal | Aksi | Audit |
|---|---|---|---|
| Gateway timeout / network error | `refund_pending` | Status dicek dengan kunci yang sama. Jika tidak ada bukti refund, error dicatat; retry endpoint memakai `refund_key` **yang sama**. | `refund_attempt` outcome `failed`. |
| Respons `2007`/post-process atau HTTP 200 tanpa bukti refund | `refund_pending` | Tidak dinyatakan gagal permanen dan **tidak** dinyatakan refunded. Retry berikutnya memanggil `fetchStatus()` lebih dulu; baru refund call jika masih belum ada bukti. | `refund_attempt` outcome `failed` dengan raw response. |
| `Duplicate refund ID` (406) | `refund_pending` | Status dicek ulang dengan kunci sama sebelum melaporkan gagal; jika refund tercatat, langsung `refunded`. | `failed` atau `confirmed` sesuai bukti. |
| Gateway sudah konfirmasi, konfirmasi lokal gagal | `refund_pending` | `in_flight` dilepaskan agar retry tidak diblokir TTL. Tidak mengulang refund call; retry ambil bukti via Status API dengan kunci sama. | Event recovery berisi `refund_key`, source, reference, error, dan `retry_policy`; `last_error` disimpan pada payment payload. |
| Dua request cancel bersamaan | `refund_pending` | `in_flight` + payment lock menolak request kedua dengan 409. | Request kedua tidak membuat gateway call/attempt baru. |
| Proses mati setelah klaim | `refund_pending`, `in_flight = true` | Setelah TTL 10 menit, retry diizinkan dengan kunci refund yang sama. | Attempt lama tetap `processed_at = null` sebagai penanda unfinished; tidak ada reconciler otomatis. |
| Webhook refund duplikat | `refunded` | Event key sama → return tanpa efek samping. | Satu event webhook dengan `processed_at`. |
| Webhook gagal verifikasi Status API / amount salah / transaksi-bedakan / key-bedakan | tidak berubah | 409/422/502, event tidak ditandai `processed_at`. Provider/local retry aman. | `outcome = failed`, `stage = verification`. |
| Refund setelah Tasker mulai | tidak berubah | 409; payment/order tidak diubah. | Event webhook tidak ditandai processed; preflight refund lokal mencatat `refund_preflight_failed`. |

Prinsip:

1. **Tidak pernah mengubah status menjadi `refunded` hanya karena request berhasil dikirim.** Harus ada bukti gateway (response Refund API yang cocok atau Status API yang cocok).
2. **`refund_key` stabil per payment.** Midtrans menerima kunci yang sama maksimal 7 hari; tidak ada rotasi otomatis. Setelah 7 hari, kebijakan manual harus ditentukan sebelum retry baru (R-09).
3. Respons ambigu bukan bukti kegagalan finansial, tetapi juga bukan bukti refund berhasil. Satu-satunya jalan aman adalah verifikasi Status API dengan kunci yang sama.

---

## 8. Temuan dan perbaikan

| ID | Severity | Temuan | Perbaikan | Status |
|---|---|---|---|---|
| F-01 | P0 | Fee 5% dipotong Tasker | `FeeService`, fee Rp2.000, entitlement penuh | Fixed |
| F-02 | P0 | Amount/fee tidak disnapshot | `payload.breakdown`, `payments.fee`, amount dari total | Fixed |
| F-03 | P0 | `processed_at` sebelum validasi | Ditulis setelah validasi + update | Fixed |
| F-04 | P0 | Perbandingan amount pakai float | Integer rupiah exact | Fixed |
| F-05 | P0 | Tidak ada state machine payment | Enum + guard transisi | Fixed |
| F-06 | P0 | Cancel paid/lock race | Gate pre-work + lock payment → order | Fixed |
| F-07 | P0 | Error wallet ditelan | Report + rethrow, rollback transisi | Fixed |
| F-08 | P1 | Duplikat transaksi pembayaran | Lock order + reuse pending | Fixed |
| F-09 | P1 | Fee lama unpaid | Realign saat payment baru | Fixed |
| F-10 | P1 | Signature/event key case-sensitive | Normalisasi + refund_key pada event refund | Fixed |
| F-11 | P1 | Simulation rawan production | Gate fail-safe + provider guard | Fixed |
| F-12 | P1 | UI angka lama | Breakdown backend-driven | Fixed |
| F-13 | P2 | Webhook publik | Signature + throttle + idempotensi | Accepted risk |
| F-14 | P0 | Refund hanya perubahan status, tanpa API call | `RefundService` + Midtrans refund + webhook validation | Implemented, integrasi belum terverifikasi |
| F-15 | P0 | Tasker bisa membatalkan order | `OrderPolicy::cancel()` Client-only + service guard + UI filter | Fixed |
| F-16 | P1 | Tasker bisa mulai saat refund aktif | Gate `InProgress` + `allowedActions()` | Fixed |

### 8.1 Remediasi tiga temuan P0 independent review

| ID | Root cause | Implementasi fix | Bukti test | Status |
|---|---|---|---|---|
| REF-01 — canonical `refund_key` | Snapshot lokal ditulis dengan field `key`, sementara `MidtransGateway::refund()` dan kebijakan idempotensi membaca `refund_key`. Gateway menerima kunci kosong/berbeda, sehingga retry berisiko membuat refund ganda. | `RefundProof` menjadi satu-satunya pembaca canonical `refund_key` (fallback `key` **read-only** untuk legacy). `RefundService` membuat kunci sekali saat snapshot belum ada, menolak kunci eksplisit kosong, memastikan kunci klaim identik dengan snapshot, dan memakai kunci yang sama pada retry. `MidtransGateway` menolak kunci kosong sebelum call. `PaymentResource`/frontend type memakai `refund_key`. Audit `refund_attempt` menyimpan key, amount, actor, dan attempt. | `RefundProofTest` (canonical/legacy/empty/exact key), `PreWorkCancellationTest` (empty key diblokir), feature scenarios: key identik di snapshot/gateway, retry key sama, empty key diblokir sebelum gateway. PHP lint PASS, 26 unit tests PASS, 29/29 feature tests PASS. | **Code-fixed; locally verified by unit + feature tests. Belum `closed` secara penuh** sampai sandbox Midtrans dijalankan. |
| REF-02 — webhook signature bukan bukti refund | Webhook dengan signature valid dipercaya sebagai final. `refund_amount`/`refund_key` tidak ikut dihitung dalam signature Midtrans, jadi penyerang/kesalahan payload bisa mengubah field tersebut tanpa membatalkan signature. | Signature tetap wajib. `PaymentService` menyimpan event lebih dulu, lalu memanggil `fetchStatus()` server-to-server di luar transaction. `RefundProof::verifyStatus()` mencocokkan order, `transaction_id`, nominal penuh, `refund_key`, status 200, dan menolak `partial_refund`/mismatch. Kegagalan verifikasi diaudit dengan `outcome=failed`, `stage=verification`, context provider; status tidak diubah. | Unit: bukti Status API valid, tanpa refund proof, amount salah, transaction mismatch, key mismatch, partial refund, 2007 bukan proof. Feature: webhook tanpa proof, amount provider salah, transaction mismatch, key mismatch, timeout audit, partial rejected, duplikat idempoten. 29/29 feature tests PASS. | **Code-fixed; locally verified by unit + feature tests. Belum `closed` secara penuh** sampai webhook sandbox asli dijalankan. |
| REF-03 — preflight sebelum gateway call | `RefundService` memanggil gateway setelah sebagian validasi; kondisi order/payment lain (actor, started_at, payment ganda, payment tidak aman) bisa baru terdeteksi setelah efek samping eksternal. Jika konfirmasi lokal gagal, tidak ada jalur recovery eksplisit. | `OrderService::preflightCancellation()` menjadi preflight tunggal yang dipakai `claim()`: actor Client pemilik, `started_at`, status order, seluruh payment order, gateway yang didukung, nominal, snapshot/amount/key consistency, dan kombinasi payment tidak aman ditolak sebelum gateway. Gateway tetap dipanggil di luar DB transaction. Kegagalan konfirmasi lokal dicatat `gateway_confirmed_local_failed` dengan retry policy memakai kunci sama. | `PreWorkCancellationTest` (actor, started, status, payment ganda, key kosong, snapshot mismatch, unpaid inconsistency). Feature: preflight blocked tanpa refund call, in-flight concurrent rejected, local confirmation failure → recovery retry tanpa refund call kedua. 29/29 feature tests PASS. | **Code-fixed; locally verified by unit + feature tests. Belum `closed` secara penuh** sampai sandbox dijalankan. |

Keputusan review independen tetap **BLOCKED**, bukan READY: unit test dan feature test lokal tidak menggantikan pembuktian integrasi Midtrans sandbox.

### 8.2 Bug tambahan yang ditemukan saat eksekusi feature test

| ID | Gejala saat test | Root cause | Perbaikan | Bukti |
|---|---|---|---|---|
| B-01 | `test_webhook_with_wrong_amount_is_rejected_and_stays_retryable` gagal: event webhook tetap dibuat (`1` bukan `0`) meski `gross_amount` salah. | `PaymentService::handleNotification()` membuat `PaymentEvent` lebih dulu; validasi amount terjadi setelah event di-claim. | Untuk notifikasi non-refund, `ensureAmountMatches()` dipanggil **sebelum** `claimNotificationEvent()`. Event refund sengaja tetap dibuat lebih dulu agar kegagalan verifikasi server-to-server tetap diaudit. | Feature test lulus; assertion tidak diubah. |
| B-02 | `test_gateway_confirmed_but_local_confirmation_failure_has_recovery_trail` error: retry ditolak dengan `Permintaan refund lain sedang diproses. Coba lagi setelah proses selesai.` | `RefundService::recordConfirmationFailure()` menulis event recovery tetapi tidak melepaskan `in_flight` pada payment, sehingga retry terblokir TTL. | Jalur recovery kini menjalankan transaksi singkat: lock payment, set `in_flight = false`, simpan `last_error`, dan tetap menulis event `gateway_confirmed_local_failed`. | Feature test lulus; retry memakai kunci refund yang sama tanpa refund call kedua. |

Catatan fixture: tidak ada assertion yang dilonggarkan atau test yang dihapus. Fixture diselaraskan dengan perilaku Midtrans/canonical key: refund webhook memakai `transaction_id` transaksi asli, dan tiga skenario yang mengekspektasi `refund-key-<id>` di-seed dengan kunci kanonik tersebut sebelum verifikasi.

---

## 9. Perubahan kode

Backend yang disentuh untuk REF-01/REF-02/REF-03 dan hardening terkait:

- `app/Services/Payments/RefundProof.php` **(baru)** — helper canonical `refund_key`, pencocokan Refund/Status API, verifikasi server-to-server, penolakan 2007/partial/mismatch.
- `app/Services/RefundService.php` **(baru)** — preflight → klaim → gateway (di luar DB transaction) → konfirmasi/gagal/recovery, audit attempt dan `gateway_confirmed_local_failed`.
- `app/Services/PaymentService.php` — webhook refund diverifikasi via `fetchStatus()` sebelum status diubah; event failure audit dengan `stage`; canonical refund snapshot; idempotensi event.
- `app/Services/OrderService.php` — `preflightCancellation()` reusable, validasi semua payment, gate cancel/start, wallet guard.
- `app/Services/Payments/MidtransGateway.php` — guard `refund_key` kosong/spasi sebelum `Transaction::refund()`.
- `app/Services/Payments/PaymentGatewayContract.php` — kontrak `refund()`/`fetchStatus()`.
- `app/Enums/PaymentStatus.php`, `app/Enums/OrderStatus.php` — state machine `refund_pending`/`refunded` dan gate `paid → cancelled`.
- `app/Policies/OrderPolicy.php`, `app/Http/Controllers/Api/V1/OrderController.php` — cancel Client-only via `RefundService`.
- `app/Http/Resources/PaymentResource.php` — ringkasan refund memakai `refund_key`.
- `config/payment.php`, `app/Services/FeeService.php` — fee flat Rp2.000 dan snapshot authority.

Frontend:

- `types/index.ts` — `PaymentRefund.refund_key` menggantikan `key`; status `refund_pending` sudah ada.
- `app/orders/[id].tsx` — render breakdown/status/refund dari backend, retry copy, cancel Client-only.

Tests yang ditambah/diperbarui:

- `tests/Unit/RefundProofTest.php` **(baru)** — canonical key, empty/ambiguous proof, verifikasi Status API, mismatch, partial refund.
- `tests/Unit/PreWorkCancellationTest.php` **(baru)** — preflight actor/start/status/all-payments/key/snapshot.
- `tests/Unit/StatusTransitionTest.php`, `tests/Unit/FeeServiceTest.php` — state machine dan fee.
- `tests/Feature/Api/V1/PaymentFundFlowTest.php` — 29 skenario fund flow/refund/webhook/preflight/recovery (lihat §10.2).
- `tests/Doubles/FakePaymentGateway.php` — hook status timeout/urutan response, `onRefund`, `refundCalls`, ambiguous/error simulation.

Konfigurasi test: `phpunit.xml` memakai `database/testing.sqlite` (bukan `:memory:`) dengan `DB_URL=""`; `.gitignore` mengabaikan file test DB tersebut agar tidak ikut ter-commit.

Migration aplikasi: **tidak dibuat dan tidak dijalankan pada DB development/production**. Schema existing (`payments.status`, `payment_events.event_key`, `event_type`) dipakai. Migration Laravel dijalankan hanya pada file `database/testing.sqlite` yang baru dan kosong untuk menyiapkan skema test.

---

## 10. Verifikasi

### 10.1 Environment dan perintah yang benar-benar dijalankan

Sebelum setup:

```text
PHP                            → 8.3.6
PDO drivers                    → mysql saja
sqlite3 extension              → tidak tersedia
phpunit.xml DB_DATABASE        → :memory:
.env.testing                   → tidak ada
.env APP_ENV/DB                → local / mysql 127.0.0.1:3306 / firstbusiness
PaymentFundFlowTest            → 29 tests, 0 passed, 29 errors ("could not find driver")
```

Sesudah setup:

```text
SQLite extension               → dimuat per-process dari /tmp/opencode/sqlite-pkg/usr/lib/php/20230831/
PDO drivers saat test          → mysql, sqlite
sqlite3 extension saat test    → tersedia
phpunit.xml DB_DATABASE        → database/testing.sqlite
phpunit.xml DB_URL             → "" (mencegah override env lain)
DB default saat test           → sqlite
DB path saat test              → /var/www/html/firstbusiness/database/testing.sqlite
```

Perintah yang benar-benar dijalankan:

```text
DB_CONNECTION=sqlite DB_DATABASE=/var/www/html/firstbusiness/database/testing.sqlite \
DB_URL= APP_ENV=testing php \
  -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/sqlite3.so \
  -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/pdo_sqlite.so \
  artisan migrate --force --no-interaction
  → PASS, migration hanya pada database/testing.sqlite

php -l (10 file PHP fund-flow yang disentuh)               → PASS
php -d extension=.../sqlite3.so -d extension=.../pdo_sqlite.so \
  vendor/bin/phpunit --filter PaymentFundFlowTest
  → PASS, 29 tests, 29 passed, 128 assertions, 0 failed, 0 error, 0 skipped
php vendor/bin/phpunit --testsuite Unit                    → PASS, 26 tests, 59 assertions
npm run lint / npm run typecheck / npm run export:web      → PASS (tahap sebelumnya; tidak ada perubahan frontend pada setup DB ini)
```

Catatan `export:web`: peringatan `Importing local resources in CSS is not supported yet` dari `node_modules/leaflet/dist/leaflet.css` bersifat non-fatal; proses export tetap selesai. Percobaan pertama dengan timeout 120.000 ms terkena timeout, lalu diulang dengan timeout 300.000 ms dan berhasil. Tidak ada build iOS/Android/EAS yang dijalankan.

### 10.2 Feature test: tereksekusi penuh pada SQLite test DB terisolasi

Audit isolasi sebelum test:

- Tidak ada `.env.testing`; `phpunit.xml` yang menentukan environment test, bukan `.env` lokal.
- `.env` lokal tetap `APP_ENV=local` dan MySQL `firstbusiness`; tidak dipakai oleh PHPUnit.
- MySQL audit: MariaDB `10.11.14`, user `firstbusiness@localhost` hanya memiliki ``GRANT ALL PRIVILEGES ON `firstbusiness`.*`` dan tidak memiliki `CREATE DATABASE`; karena itu tidak dibuat MySQL test DB dan koneksi development tidak dipakai.
- Karena `sudo` tidak tersedia dan `pdo_sqlite` belum terpasang sistem-wide, paket `php8.3-sqlite3` diunduh dan diekstrak ke `/tmp/opencode/sqlite-pkg`. Extension `sqlite3.so` dan `pdo_sqlite.so` dimuat hanya per-perintah PHP. Tidak ada konfigurasi PHP global yang diubah.
- File `database/testing.sqlite` dibuat baru dan seluruh migration dijalankan hanya pada file itu. File tersebut ditambahkan ke `.gitignore`.
- Konfigurasi test divalidasi: `default=sqlite` dan `database=/var/www/html/firstbusiness/database/testing.sqlite`.

Hasil eksekusi akhir:

```text
php -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/sqlite3.so \
    -d extension=/tmp/opencode/sqlite-pkg/usr/lib/php/20230831/pdo_sqlite.so \
    vendor/bin/phpunit --filter PaymentFundFlowTest
→ PASS: 29 tests, 29 passed, 128 assertions, 0 failed, 0 errors, 0 skipped
```

`FakePaymentGateway` dipakai di seluruh skenario; tidak ada request Midtrans, refund nyata, payout, atau kredensial production. Tidak ada assertion yang diubah agar test lulus dan tidak ada test yang dihapus. Dua bug implementasi ditemukan dan diperbaiki (lihat §8.2); tiga fixture diselaraskan dengan `transaction_id` asli dan kunci refund kanonik tanpa melemahkan ekspektasi.

Cakupan 29 skenario yang sudah tereksekusi dan lulus:

- Fund flow dasar: fee/snapshot, reuse pending transaction, webhook duplikat, amount mismatch, late payment, cancel gate, wallet credit sekali (7 skenario).
- REF-01: refund penuh Rp102.000, key canonical identik di snapshot/gateway, retry key sama, key eksplisit kosong ditolak sebelum gateway (4 skenario).
- REF-02: webhook refund duplikat, partial rejected, tanpa Status API proof, amount provider salah, transaction mismatch, key mismatch, timeout audit, refund setelah started ditolak (8 skenario).
- REF-03: actor Tasker ditolak, started ditolak, payment belum sukses, gateway failure → `refund_pending`, concurrent/in-flight rejected, payment `refund_pending`/`paid` lain memblokir, snapshot inconsistent memblokir, gateway confirmed + local confirmation failure → recovery (10 skenario).

Unit test yang lolos mencakup `RefundProof` (canonical/legacy key, empty key, 2007 ambiguity, exact key/amount, Status API proof, partial refund, mismatch) dan `PreWorkCancellation` (actor, started, status, multiple payments, empty key, snapshot mismatch, unpaid order).

### 10.3 Yang tidak diverifikasi

- Midtrans refund sungguhan (sandbox/production) dan callback webhook refund asli.
- Perilaku provider untuk GoPay Static QRIS, `406 duplicate`, dan `2007 post-process`.
- End-to-end Snap UI + webhook + refund di staging dengan DB terpisah.
- Build iOS/Android/EAS.
- Migration, seeder, atau perubahan data pada DB development/production.
- `pdo_sqlite` terpasang permanen sistem-wide/CI; saat ini extension hanya dimuat per-process dari path user-local.
- Penjalanan otomatis 29 feature test di CI dengan test DB terisolasi.

---

## 11. Risiko residual

| ID | Risiko | Mitigasi saat ini | Tindak lanjut |
|---|---|---|---|
| R-01 | Feature test baru terverifikasi lokal, belum dijalankan otomatis di CI. | 29/29 feature test dan 26/26 unit test PASS pada SQLite test DB terisolasi. | Tambahkan job CI dengan `pdo_sqlite` dan `database/testing.sqlite`; jangan anggap P0 `closed` sebelum sandbox Midtrans lulus. |
| R-02 | Integrasi Midtrans refund/webhook belum dibuktikan. | Contract + fake gateway + validasi Status API. | Uji sandbox dengan kredensial testing, webhook terkontrol, dan nominal kecil; bukan produksi. |
| R-03 | Field webhook refund tidak dilindungi signature Midtrans. | Signature tetap wajib; status/refund diverifikasi server-to-server sebelum perubahan lokal. | Uji payload webhook dimodifikasi di sandbox; monitor event `stage=verification`. |
| R-04 | Kunci refund sama hanya berlaku ±7 hari di Midtrans. | Tidak ada rotasi otomatis; retry memakai kunci yang sama. | Tentukan prosedur manual/out-of-band setelah 7 hari sebelum retry baru. |
| R-05 | `in_flight` bisa macet jika proses mati. | TTL 10 menit; retry memakai kunci sama; attempt lama tetap audit. | Tambah worker/reconciler untuk klaim stale; jangan auto-rotate key. |
| R-06 | Gateway sudah konfirmasi tetapi konfirmasi lokal gagal. | `in_flight` dilepaskan, `last_error` disimpan, event `gateway_confirmed_local_failed` + retry via Status API dengan kunci sama. | Tambah alert/ops runbook dan rekonsiliasi otomatis. |
| R-07 | Respons 2007/HTTP 200 tanpa bukti refund. | Dianggap ambigu, bukan sukses dan bukan gagal permanen; retry cek status dulu. | Uji perilaku sandbox asli; tambah backoff 1s/5s bila diperlukan. |
| R-08 | Gateway call create payment masih di dalam DB lock. | Idempotensi pending payment. | Evaluasi outbox/`processing` state terpisah dari REF-01/02/03. |
| R-09 | Legacy paid order memakai entitlement/config lama. | Snapshot lama dipertahankan; refund memakai `payments.amount`. | Decision + migration terpisah bila ingin diselaraskan. |
| R-10 | Webhook publik. | SHA512 + `hash_equals`, throttle, idempotensi per `event_key`/`refund_key`. | Monitoring event `processed_at = null`, 409/422/502 refund. |
| R-11 | Tidak ada validasi finansial produksi/staging. | Semua test memakai fake gateway; tidak ada aksi finansial nyata. | Lakukan staging sandbox + verifikasi saldo/refund sebelum keputusan go-live. |
| R-12 | `pdo_sqlite` tidak terpasang sistem-wide; test bergantung pada extension user-local di `/tmp/opencode/sqlite-pkg`. | Extension dimuat per-process lewat `php -d extension=...`; tidak ada perubahan konfigurasi PHP global. | Pasang `php8.3-sqlite3` di image CI/server agar feature test dapat dijalankan tanpa path lokal. |
| R-13 | `database/testing.sqlite` sengaja tidak ikut repo. | `.gitignore` mengabaikan file; skema test dapat dibuat ulang dengan migration pada file kosong. | Pastikan CI membuat dan memigrasi test DB sebelum menjalankan feature suite. |

---

## 12. Kesiapan staging dan keputusan akhir

**Keputusan: STAGING BELUM READY — independent review tetap BLOCKED.**

Status P0:

- REF-01, REF-02, REF-03 sudah **diremediasi di level kode** dan diverifikasi lokal dengan 26 unit test (59 assertions) serta 29 feature test `PaymentFundFlowTest` (128 assertions; **29/29 PASS, 0 failed, 0 error, 0 skipped**) pada SQLite test DB terisolasi.
- Feature test refund **sudah terverifikasi secara lokal** memakai `FakePaymentGateway`; tidak ada refund, payout, atau transaksi Midtrans nyata.
- Ketiganya **belum dinyatakan `closed` secara penuh** karena integrasi Midtrans sandbox/webhook asli belum diuji.
- Lint/typecheck/export dan test lokal **tidak** membuktikan alur finansial end-to-end; status integrasi tetap **belum terverifikasi**.

Sebelum readiness berubah:

1. Pastikan CI menjalankan 29 feature test di SQLite test DB terisolasi dengan `pdo_sqlite` tersedia.
2. Uji refund + webhook di Midtrans sandbox dengan kredensial testing, DB staging terpisah, dan nominal terkontrol: signature valid, Status API verification, duplikat webhook, partial refund, 2007, retry kunci sama.
3. Verifikasi secara manual bahwa payment `refunded`, order `cancelled`, Tasker tidak dikredit, dan `refund_key` identik di snapshot/gateway.
4. Siapkan runbook untuk stale `in_flight`, `gateway_confirmed_local_failed`, dan batas 7 hari kunci refund.

Tidak ada production DB access, refund sungguhan, transaksi Midtrans sungguhan, migration/seed pada DB development/production, commit, push, merge, atau deploy yang dilakukan. Semua perubahan lokal dipertahankan. Tidak ada kredensial Midtrans production yang dipakai.
