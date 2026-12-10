# Verifikasi Fase 0 - FirstBusiness Audit Remediation

Tanggal: 2026-11-02

## V1. OrderSubmissionController@file
- File: `app/Http/Controllers/Api/V1/OrderSubmissionController.php`
- Route: `GET|HEAD api/v1/order-submissions/{submission}/file order-submissions.file`
- Auth: **Tidak memakai auth:sanctum** (disebutkan di komentar)
- Cek kepemilikan/peserta order: **TIDAK ADA** - hanya cek file exists di disk
- Disk: `Storage::disk('local')`
- Kesimpulan: **CRITICAL - IDOR / akses tidak terotorisasi. Siapa pun yang tahu URL bisa mengakses file. Perlu ditambahkan pengecekan peserta order + signed URL atau auth+policy.**

## V2. PaymentService/MidtransGateway verifySignature
- `PaymentService@verifySignature` delegasi ke gateway
- `MidtransGateway@verifySignature`: menggunakan `hash('sha512', implode('', [order_id, status_code, gross_amount, serverKey]))`, bandingkan dengan `hash_equals` ke `signature_key`. 
- **Issue**: `hash_equals` membandingkan string apa adanya, tapi di webhook controller signature_key bisa case-sensitive; di Midtrans umumnya hex lowercase/uppercase bisa beda. Gateway membandingkan langsung tanpa strtolower. Bandingkan dengan anjuran audit (gunakan `strtolower` pada expected vs payload).
- `server_key` diambil dari config. Jika kosong return false.
- Sumber: config('services.midtrans.server_key')

## V3. PaymentService flow
- `createForOrder`: cek order payable, reuse pending payment, pastikan gateway configured, buat payment dengan reference FB-..., simpan payload redirect_url/token
- `handleNotification`: lookup by gateway_reference = payload['order_id'], buat PaymentEvent via createOrFirst (idempotent), panggil ensureAmountMatches, panggil applyStatus
- `simulatePayment`: buat payment langsung status Paid dengan reference SIM-..., panggil markOrderPaid
- `applyStatus`: lockForUpdate payment, skip jika sudah Paid, map status, update payment, kalo Paid panggil markOrderPaid
- `markOrderPaid`: lockForUpdate order, hanya kalo status Created -> transition ke Paid via orderService
- Issues: amount matching hanya cek jika gross_amount tidak kosong; comparison pakai (int)round(float). Signature verification ada tapi perlu diperkuat.

## V4. WalletService
- `creditForOrder`: DB::transaction, lockForUpdate wallet, cek `hasOrderCredit(orderId)` untuk cegah double-credit, tambah balance, buat wallet_transaction
- `hasOrderCredit`: cek ada transaksi credit dengan reference_type='order' dan reference_id=orderId
- **Issues**: di OrderService@approve() ada try-catch yang menelan error kredit dompet (komentar "Jangan gagalkan approve jika kredit dompet gagal"). Ini bertentangan dengan anjuran BE-03/EC-01 - kredit tidak boleh gagal diam-diam. Perlu logging + mekanisme retry/alerting.

## V5. SubmitOrderRequest
- File: `app/Http/Requests/SubmitOrderRequest.php` (belum dibaca penuh)
- Perlu dicek rules untuk file upload

## V6. Frontend
- Simulasi bayar ada di UI (tombol simulasi) - perlu disembunyikan di production
- File bukti ditampilkan via link

## Temuan Baru
NEW-01: OrderSubmissionController.file tidak ada authz - akses file bukti tidak terlindungi (IDOR)
NEW-02: OrderService@approve menelan error kredit dompet (silent failure)
NEW-03: Payment gateway simulation bisa diakses via endpoint pay
