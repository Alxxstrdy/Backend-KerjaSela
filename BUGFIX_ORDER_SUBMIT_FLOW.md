# Bugfix: Order Submit Flow (Worker Tidak Bisa Submit 2x)

Tanggal: 2026-10-29

## Latar Belakang
Saat worker mengirim bukti hasil kerja (submit), setelah submit muncul aksi "Mulai kerjakan" lagi di FE sehingga worker bisa mengerjakan/submit ulang. Seharusnya setelah submit, worker menunggu persetujuan tasker. Tasker yang bisa menyetujui atau meminta revisi. Jika revisi diminta, worker baru bisa mengerjakan dan kirim ulang bukti.

## Root Cause
1. `OrderService@allowedActions()` masih menggunakan `canTransitionTo()` secara umum untuk menentukan aksi `start` dan `submit`, sehingga bisa menampilkan aksi yang tidak sesuai status saat ini.
2. `OrderPolicy@start()` hanya mengizinkan worker untuk melakukan aksi `start`, padahal tasker perlu bisa "minta revisi" dengan mengembalikan order ke `in_progress`.

## Perubahan Backend

### 1) `app/Services/OrderService.php`
File: `app/Services/OrderService.php` (method `allowedActions`)

**Sebelum:**
```php
if ($order->worker_id === $user->id) {
    if ($order->status->canTransitionTo(OrderStatus::InProgress)) {
        $actions[] = 'start';
    }

    if ($order->status->canTransitionTo(OrderStatus::Submitted)) {
        $actions[] = 'submit';
    }
}

if ($order->employer_id === $user->id) {
    if ($order->status->canTransitionTo(OrderStatus::Paid)) {
        $actions[] = 'pay';
    }

    if ($order->status->canTransitionTo(OrderStatus::Completed)) {
        $actions[] = 'approve';
    }
}
```

**Sesudah:**
```php
if ($order->worker_id === $user->id) {
    if ($order->status === OrderStatus::Paid) {
        $actions[] = 'start';
    }

    if ($order->status === OrderStatus::InProgress) {
        $actions[] = 'submit';
    }
}

if ($order->employer_id === $user->id) {
    if ($order->status->canTransitionTo(OrderStatus::Paid)) {
        $actions[] = 'pay';
    }

    if ($order->status === OrderStatus::Submitted) {
        $actions[] = 'approve';
    }

    if ($order->status === OrderStatus::Submitted) {
        $actions[] = 'start'; // kirim revisi / minta perbaikan (kembali ke in_progress)
    }
}

return array_values(array_unique($actions));
```

**Penjelasan:**
- **Worker:** `start` hanya muncul saat `status = Paid`. `submit` hanya muncul saat `status = InProgress`. Setelah submit menjadi `Submitted`, kedua aksi hilang. Worker tidak bisa submit ulang atau mulai kerja lagi.
- **Tasker:** `approve` hanya muncul saat `status = Submitted`. Ditambahkan `start` saat `status = Submitted` untuk fitur **minta revisi** (mengembalikan status ke `InProgress`).
- Ditambahkan `array_values(array_unique($actions))` untuk mencegah duplikasi aksi.

### 2) `app/Policies/OrderPolicy.php`
File: `app/Policies/OrderPolicy.php` (method `start`)

**Sebelum:**
```php
public function start(User $user, Order $order): bool
{
    return $user->id === $order->worker_id;
}
```

**Sesudah:**
```php
public function start(User $user, Order $order): bool
{
    if ($user->id === $order->worker_id) {
        return true;
    }
    if ($user->id === $order->employer_id && $order->status === \App\Enums\OrderStatus::Submitted) {
        return true;
    }
    return false;
}
```

**Penjelasan:**
Mengizinkan tasker memanggil endpoint `POST /api/v1/orders/{order}/start` saat status `Submitted` untuk meminta revisi. Tanpa ini, request akan ditolak oleh Policy dengan status `403 Forbidden`.

## Alur yang Benar (Setelah Perbaikan)

| Status | Pihak | Aksi yang Muncul | Keterangan |
|---|---|---|---|
| `Created` | Tasker | `pay` (jika bisa transisi ke `Paid`) | Menunggu pembayaran |
| `Paid` | Worker | `start` | Bisa mulai mengerjakan |
| `InProgress` | Worker | `submit` | Bisa kirim bukti hasil kerja |
| `Submitted` | Worker | *Tidak ada* | Menunggu review tasker. Tidak bisa submit/start lagi |
| `Submitted` | Tasker | `approve`, `start` (Minta Revisi) | Bisa setujui atau minta perbaikan |
| `InProgress` (setelah revisi) | Worker | `submit` | Bisa kirim ulang bukti hasil kerja |
| `Completed` | Kedua | *Tidak ada* | Selesai. Otomatis kredit dompet ke worker (jika belum) |
| `Cancelled` | Kedua (jika bisa transisi) | `cancel` | Dibatalkan |

## Endpoint Terkait

| Method | Endpoint | Fungsi | Catatan |
|---|---|---|---|
| `POST` | `/api/v1/orders/{order}/start` | Mulai kerja / Minta revisi | Worker saat `Paid` → `InProgress`. Tasker saat `Submitted` → `InProgress` |
| `POST` | `/api/vId/orders/{order}/submit` | Kirim bukti hasil kerja | Hanya worker saat `InProgress`. Otomatis transisi ke `Submitted` |
| `POST` | `/api/vId/orders/{order}/approve` | Setujui hasil kerja | Hanya tasker saat `Submitted`. Transisi ke `Completed` + auto-credit ke dompet worker |
| `GET` | `/api/vId/orders/{order}` | Detail order | Menampilkan `available_actions` dari `OrderService@allowedActions()` |

> Catatan: Ada typo "vId" pada penulisan di atas, seharusnya `/api/v1/...`

## Sinkronisasi dengan FE

FE sudah menggunakan `available_actions` dari response API `/api/v1/orders/{order}` (lihat `app/orders/[id].tsx`). Dengan perubahan backend ini:

- Setelah worker submit, `available_actions` untuk worker akan kosong → tombol aksi hilang, FE menampilkan status "Menunggu persetujuan tasker".
- Tasker akan melihat tombol `approve` dan `start` saat status `Submitted` → bisa klik "Minta Revisi" untuk mengembalikan ke `InProgress`.

**Tidak ada perubahan wajib di FE** karena FE sudah membaca `available_actions` secara dinamis. Perbaikan ini murni di backend.

## Validasi

Setelah perubahan, lakukan clear cache:
```bash
cd /var/www/html/firstbusiness
php artisan route:clear
php artisan config:clear
php artisan cache:clear
```
