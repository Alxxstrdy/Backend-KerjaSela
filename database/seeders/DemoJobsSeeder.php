<?php

namespace Database\Seeders;

use App\Enums\BudgetType;
use App\Enums\JobStatus;
use App\Enums\WorkMode;
use App\Models\JobPost;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menyiapkan data demo bersih: semua task lama dihapus, lalu diisi task
 * baru yang masing-masing punya koordinat sendiri supaya filter "dekat
 * saya" dan marker peta memakai lokasi task sebenarnya.
 *
 * Jalankan: php artisan db:seed --class=DemoJobsSeeder
 */
class DemoJobsSeeder extends Seeder
{
    public function run(): void
    {
        $this->wipe();

        $employers = [1, 3, 4, 5, 6, 7, 8];

        foreach ($this->jobs() as $index => $job) {
            $title = $job[0];

            JobPost::create([
                'employer_id' => $employers[$index % count($employers)],
                'title' => $title,
                'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
                'description' => $job[10],
                'category_id' => $job[1],
                'work_mode' => $job[3],
                'city_id' => $job[2],
                'address' => $job[4],
                'latitude' => $job[5],
                'longitude' => $job[6],
                'budget_min' => $job[7],
                'budget_max' => $job[8],
                'budget_type' => $job[9],
                'deadline_at' => now()->addDays($job[11]),
                'spots_total' => $job[12],
                'spots_filled' => 0,
                'status' => JobStatus::Published,
                'requirements' => $job[13],
                'published_at' => now()->subHours(($index + 1) * 3),
                'views_count' => random_int(20, 340),
            ]);
        }

        $count = JobPost::query()->published()->count();

        $this->command?->info("DemoJobsSeeder: {$count} task tayang dengan koordinat sendiri.");
    }

    /**
     * Hapus data transaksi & task lama dengan urutan yang aman terhadap FK.
     */
    private function wipe(): void
    {
        DB::transaction(function (): void {
            DB::table('payment_events')->delete();
            DB::table('payments')->delete();
            DB::table('order_submissions')->delete();
            DB::table('order_status_histories')->delete();
            DB::table('orders')->delete();
            DB::table('job_applications')->delete();
            DB::table('job_posts')->delete();
        });
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function jobs(): array
    {
        return [
            [
                'Desain Feed Instagram untuk Coffee Shop Menteng', 14, 1, 'online', 'Menteng, Jakarta Pusat',
                -6.1944, 106.8229, 900000, 1500000, 'fixed',
                "Coffee shop kecil di Menteng butuh 9 konten feed Instagram dan 6 story highlight.\n\nKami sudah punya logo dan foto produk. Kamu tinggal merapikan layout, menulis caption singkat, dan menyiapkan file siap unggah.\n\nReferensi gaya: hangat, natural, tidak ramai.",
                14, 1, ['Figma/Canva', 'Portofolio feed IG', 'Paham brand coffee shop'],
            ],
            [
                'Landing Page UMKM Kuliner', 8, 1, 'online', 'Senen, Jakarta Pusat',
                -6.2246, 106.8420, 2500000, 4000000, 'fixed',
                "UMKM katering di Senen butuh landing page satu halaman untuk menerima pesanan harian.\n\nIsi: hero, paket katering, galeri, testimoni, form pesanan via WhatsApp. Mobile-first dan cepat dibuka.\n\nBoleh pakai Next.js atau HTML/CSS statis.",
                21, 1, ['Next.js atau HTML/CSS', 'Responsive mobile', 'Integrasi WhatsApp'],
            ],
            [
                'Edit Video Reels 30 Detik untuk Brand Skincare', 32, 1, 'online', 'Cikini, Jakarta Pusat',
                -6.2200, 106.8300, 750000, 1200000, 'fixed',
                "Kami punya 12 klip mentah produk skincare. Butuh 3 video reels vertikal 30 detik dengan subtitle, transisi halus, dan musik bebas royalti.\n\nOutput: MP4 1080x1920, tanpa watermark.",
                10, 3, ['Premiere/CapCut', 'Subtitle Indonesia', 'Portofolio reels'],
            ],
            [
                'Logo & Brand Guideline Studio Yoga', 5, 2, 'hybrid', 'Kebayoran Baru, Jakarta Selatan',
                -6.2615, 106.8106, 3000000, 5000000, 'fixed',
                "Studio yoga baru di Kebayoran Baru butuh identitas visual: logo utama, logo sekunder, palet warna, tipografi, dan contoh penerapan di signage serta Instagram.\n\nGuideline minimal 8 halaman PDF.",
                30, 1, ['Logo design', 'Brand guideline', 'File vektor'],
            ],
            [
                'Kelola Iklan Meta untuk Toko Online', 17, 4, 'online', 'Grogol, Jakarta Barat',
                -6.1683, 106.7588, 1500000, 2500000, 'fixed',
                "Toko online aksesoris di Grogol ingin menaikkan penjualan lewat Meta Ads.\n\nScope: audit akun, siapkan 3 audiens, 6 variasi kreatif, dan laporan mingguan selama 1 bulan. Budget iklan terpisah dari fee.",
                28, 1, ['Pengalaman Meta Ads', 'Copywriting iklan', 'Laporan performa'],
            ],
            [
                'Aplikasi Kasir Sederhana (React Native)', 9, 5, 'onsite', 'Kelapa Gading, Jakarta Utara',
                -6.1417, 106.8300, 6000000, 9000000, 'fixed',
                "Warung makan di Kelapa Gading butuh aplikasi kasir Android sederhana: daftar menu, transaksi, cetak struk Bluetooth, dan rekap harian.\n\nData boleh disimpan lokal (SQLite) tanpa backend. Butuh APK siap pasang.",
                45, 1, ['React Native', 'SQLite', 'Cetak struk Bluetooth'],
            ],
            [
                'Desain UI/UX Aplikasi Reservasi Klinik', 3, 6, 'hybrid', 'Dago, Bandung',
                -6.9175, 107.6191, 4500000, 7000000, 'fixed',
                "Klinik gigi di Dago butuh desain UI/UX aplikasi reservasi pasien.\n\nDeliverable: user flow, wireframe, high-fidelity 18 layar (pasien & admin), dan prototype Figma yang bisa diklik.\n\nWajib riset singkat 3 pasien existing.",
                35, 1, ['Figma', 'Prototype interaktif', 'Riset pengguna'],
            ],
            [
                'Copywriting Halaman About Perusahaan', 26, 6, 'online', 'Buah Batu, Bandung',
                -6.9025, 107.6188, 600000, 1000000, 'fixed',
                "Perusahaan konsultan SDM di Bandung butuh copywriting halaman About Us dan 4 halaman layanan.\n\nNada: profesional, hangat, tidak kaku. Panjang 400–600 kata per halaman, sudah SEO dasar.",
                12, 1, ['Copywriting B2B', 'SEO dasar', 'Bahasa Indonesia'],
            ],
            [
                'Foto Produk 20 SKU Fashion', 34, 6, 'onsite', 'Riau Street, Bandung',
                -6.9333, 107.6100, 2000000, 3200000, 'fixed',
                "Brand fashion lokal butuh foto produk 20 SKU: 3 angle per SKU dengan background putih dan 2 foto gaya lifestyle.\n\nTermasuk editing warna dan retouch ringan. Studio/lokasi diatur penyedia jasa.",
                18, 1, ['Product photography', 'Lighting studio', 'Editing warna'],
            ],
            [
                'Desain Menu & Feed Instagram untuk Kafe', 2, 12, 'hybrid', 'Prawirotaman, Yogyakarta',
                -7.7956, 110.3695, 800000, 1400000, 'fixed',
                "Kafe kecil di Prawirotaman sedang buka cabang dan butuh desainer untuk merapikan identitas visual: menu cetak (A4 lipat), 6 template feed Instagram, serta 3 story highlight.\n\nKami sudah punya logo dan palette warna; tugasmu menerjemahkannya jadi layout yang bersih dan mudah dibaca.",
                16, 1, ['Desain menu cetak', 'Template Instagram', 'Figma/Canva'],
            ],
            [
                'Artikel Blog SEO 5 Postingan', 25, 12, 'online', 'Sleman, Yogyakarta',
                -7.8100, 110.3600, 1000000, 1600000, 'fixed',
                "Toko tanaman hias di Sleman butuh 5 artikel blog 900 kata bertema perawatan tanaman indoor.\n\nSetiap artikel: keyword utama, meta description, heading rapi, dan minimal 2 sumber terpercaya. Bebas plagiarisme.",
                14, 1, ['SEO writing', 'Riset keyword', 'Bahasa Indonesia'],
            ],
            [
                'Voice Over Iklan Radio Lokal', 42, 12, 'online', 'Kota Yogyakarta',
                -7.7800, 110.3800, 400000, 700000, 'fixed',
                "Butuh voice over pria/wanita untuk iklan radio 30 detik sebuah kafe.\n\nNaskah sudah tersedia. Output WAV bersih, tanpa musik, 2 variasi tempo (energik & santai). Revisi maksimal 1 kali.",
                7, 1, ['Mikrofon condenser', 'Rekaman bersih', 'File WAV'],
            ],
            [
                'Website Company Profile Kontraktor', 8, 13, 'online', 'Rungkut, Surabaya',
                -7.2575, 112.7521, 4500000, 7000000, 'fixed',
                "Kontraktor bangunan di Rungkut butuh website company profile 7 halaman: home, tentang, layanan, proyek, blog, karier, kontak.\n\nResponsive, SEO dasar, dan admin panel sederhana untuk update proyek. Boleh WordPress atau Laravel.",
                30, 1, ['CMS/admin panel', 'Responsive', 'SEO dasar'],
            ],
            [
                'Motion Graphics Opening YouTube', 31, 13, 'online', 'Wonokromo, Surabaya',
                -7.2900, 112.7300, 850000, 1300000, 'fixed',
                "Channel edukasi keuangan butuh opening motion graphics 8 detik dan lower third.\n\nGaya flat modern, warna mengikuti brand (navy & oranye). Output After Effects project + MP4 transparan.",
                12, 1, ['After Effects', 'Flat modern', 'Alpha channel'],
            ],
            [
                'Kelola Social Media Villa di Ubud', 14, 16, 'online', 'Ubud, Denpasar',
                -8.6705, 115.2126, 2000000, 3000000, 'fixed',
                "Villa di Ubud butuh pengelolaan Instagram 1 bulan: 12 feed, 20 story, balas DM/komentar, dan laporan insight mingguan.\n\nFoto dan video stok villa sudah tersedia. Bahasa konten: Indonesia + Inggris ringan.",
                30, 1, ['Instagram', 'Copywriting bilingual', 'Laporan insight'],
            ],
            [
                'Video Promo Drone 45 Detik', 32, 16, 'onsite', 'Sanur, Denpasar',
                -8.6900, 115.2200, 2500000, 4000000, 'fixed',
                "Butuh video promo villa 45 detik dengan footage drone dan interior.\n\nTermasuk pengambilan gambar 1 hari di Sanur, color grading, musik bebas royalti, dan subtitle. Output 16:9 dan 9:16.",
                20, 1, ['Drone', 'Color grading', 'Video editing'],
            ],
            [
                'Desain Kemasan Kopi Arabika', 2, 17, 'online', 'Medan Baru, Medan',
                3.5952, 98.6722, 1500000, 2400000, 'fixed',
                "Roastery kopi arabika di Medan butuh desain kemasan 250g dan 1kg untuk 3 varian.\n\nDeliverable: desain cetak siap produksi (CMYK, bleed), mockup 3D, dan panduan warna. Sertakan opsi label stiker.",
                18, 1, ['Desain kemasan', 'File siap cetak', 'Mockup 3D'],
            ],
            [
                'Toko Online: Setup SEO Dasar', 15, 17, 'online', 'Medan Petisah, Medan',
                3.5800, 98.6900, 1200000, 2000000, 'fixed',
                "Toko online perlengkapan bayi di Medan baru pindah ke Shopify. Butuh setup SEO dasar: riset 20 keyword, optimasi title/meta 15 produk, sitemap, dan panduan internal.\n\nLaporan sebelum-sesudah wajib ada.",
                14, 1, ['SEO on-page', 'Shopify', 'Riset keyword'],
            ],
            [
                'Aplikasi Absensi Karyawan (Flutter)', 9, 23, 'online', 'Panakkukang, Makassar',
                -5.1477, 119.4327, 5500000, 8000000, 'fixed',
                "Perusahaan distribusi di Makassar butuh aplikasi absensi karyawan: login, check-in/out dengan GPS, riwayat, dan rekap bulanan.\n\nBackend sederhana (Laravel) sekalian. Target 40 karyawan lapangan. Butuh APK Android.",
                40, 1, ['Flutter', 'GPS check-in', 'Laravel API'],
            ],
            [
                'Ilustrasi Maskot Brand Camilan', 4, 23, 'online', 'Rappocini, Makassar',
                -5.1700, 119.4200, 1800000, 2800000, 'fixed',
                "Brand camilan rumput laut butuh maskot karakter lucu untuk kemasan dan media sosial.\n\nDeliverable: 1 karakter utama (3 ekspresi), 5 pose aktivitas, file vektor, dan panduan penggunaan warna.",
                21, 1, ['Ilustrasi vektor', 'Character design', 'File AI/SVG'],
            ],
            [
                'Landing Page Event Workshop', 8, 10, 'online', 'Simpang Lima, Semarang',
                -6.9932, 110.4203, 1800000, 3000000, 'fixed',
                "Workshop karier di Semarang butuh landing page event: hero, agenda, profil pembicara, harga tiket, FAQ, dan form pendaftaran.\n\nIntegrasi pembayaran Midtrans mode sandbox. Selesai dalam 2 minggu.",
                14, 1, ['Landing page', 'Midtrans sandbox', 'Form pendaftaran'],
            ],
            [
                'Edit Podcast 3 Episode', 32, 10, 'online', 'Banyumanik, Semarang',
                -7.0050, 110.4380, 900000, 1500000, 'fixed',
                "Podcast bisnis sudah merekam 3 episode (masing-masing 45 menit). Butuh editing audio + potongan video vertikal untuk reels.\n\nDeliverable: 3 audio bersih, 9 klip reels 60 detik dengan subtitle, dan thumbnail episode.",
                16, 1, ['Audio cleanup', 'Subtitle', 'Klip vertikal'],
            ],
            [
                'Audit UI Aplikasi Mobile', 3, 14, 'online', 'Klojen, Malang',
                -7.9666, 112.6326, 2200000, 3500000, 'fixed',
                "Aplikasi mobile kami sudah berjalan tetapi retensi rendah. Butuh audit UI/UX: heuristic evaluation 10 layar, analisis flow onboarding, dan rekomendasi prioritas.\n\nOutput: dokumen 15 halaman + presentasi 30 menit.",
                20, 1, ['Heuristic evaluation', 'UX audit', 'Presentasi'],
            ],
            [
                'Setup Google Ads untuk Les Privat', 17, 14, 'online', 'Lowokwaru, Malang',
                -7.9800, 112.6200, 1000000, 1800000, 'fixed',
                "Bimbel les privat di Malang ingin mendapat pendaftar lewat Google Ads.\n\nScope: setup campaign search, 2 ad group, keyword riset, 4 iklan responsif, conversion tracking WhatsApp, dan optimasi 2 minggu.",
                18, 1, ['Google Ads', 'Conversion tracking', 'Copywriting iklan'],
            ],
            [
                'Backend API untuk Aplikasi Donasi', 10, 19, 'online', 'Ilir Barat, Palembang',
                -2.9761, 104.7754, 5000000, 7500000, 'fixed',
                "Yayasan sosial di Palembang butuh REST API untuk aplikasi donasi: autentikasi, kampanye, donasi, upload bukti transfer, dan laporan.\n\nStack bebas (Laravel/Node). Wajib dokumentasi OpenAPI dan seed data demo.",
                35, 1, ['REST API', 'Autentikasi', 'Dokumentasi OpenAPI'],
            ],
            [
                'Narasi Video Company Profile', 42, 19, 'online', 'Bukit Besar, Palembang',
                -2.9900, 104.7600, 500000, 900000, 'fixed',
                "Butuh narasi voice over 2 menit untuk video company profile perusahaan logistik.\n\nNaskah disediakan. Suara pria dewasa, tempo tenang dan meyakinkan. Output WAV + MP3.",
                10, 1, ['Voice over pria', 'Rekaman bersih', 'WAV & MP3'],
            ],
            [
                'Desain Logo Batik Modern', 5, 11, 'online', 'Laweyan, Surakarta',
                -7.5755, 110.8243, 1500000, 2500000, 'fixed',
                "UMKM batik di Laweyan butuh logo modern yang tetap mengambil motif tradisional.\n\nDeliverable: 3 konsep awal, 1 logo terpilih, file vektor, versi horizontal/vertikal, dan palet warna.",
                14, 1, ['Logo design', 'Motif batik', 'File vektor'],
            ],
            [
                'Animasi 2D Edukasi Anak', 30, 7, 'online', 'Bogor Tengah, Bogor',
                -6.5971, 106.8060, 3500000, 5500000, 'fixed',
                "Butuh animasi 2D 90 detik untuk video edukasi anak tentang cuci tangan.\n\nGaya kartun ceria, karakter anak & hewan, voice over anak, musik ceria. Output MP4 1080p dan subtitle Indonesia.",
                28, 1, ['Animasi 2D', 'Karakter kartun', 'Subtitle'],
            ],
        ];
    }
}
