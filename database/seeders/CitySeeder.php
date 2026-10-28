<?php

namespace Database\Seeders;

use App\Models\City;
use Illuminate\Database\Seeder;

class CitySeeder extends Seeder
{
    /**
     * Seed kota & kabupaten yang dipakai sebagai referensi lokasi task.
     */
    public function run(): void
    {
        $cities = [
            // Banten
            ['name' => 'Kabupaten Lebak', 'province' => 'Banten', 'type' => 'regency'],
            ['name' => 'Kabupaten Pandeglang', 'province' => 'Banten', 'type' => 'regency'],
            ['name' => 'Kabupaten Serang', 'province' => 'Banten', 'type' => 'regency'],
            ['name' => 'Kabupaten Tangerang', 'province' => 'Banten', 'type' => 'regency'],
            ['name' => 'Kota Cilegon', 'province' => 'Banten', 'type' => 'city'],
            ['name' => 'Kota Serang', 'province' => 'Banten', 'type' => 'city'],
            ['name' => 'Kota Tangerang', 'province' => 'Banten', 'type' => 'city'],
            ['name' => 'Kota Tangerang Selatan', 'province' => 'Banten', 'type' => 'city'],

            // DKI Jakarta
            ['name' => 'Kabupaten Kepulauan Seribu', 'province' => 'DKI Jakarta', 'type' => 'regency'],
            ['name' => 'Kota Jakarta Barat', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Kota Jakarta Pusat', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Kota Jakarta Selatan', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Kota Jakarta Timur', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Kota Jakarta Utara', 'province' => 'DKI Jakarta', 'type' => 'city'],

            // Jawa Barat
            ['name' => 'Kabupaten Bandung', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Bandung Barat', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Bekasi', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Bogor', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Ciamis', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Cianjur', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Cirebon', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Garut', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Indramayu', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Karawang', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Kuningan', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Majalengka', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Pangandaran', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Purwakarta', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Subang', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Sukabumi', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Sumedang', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kabupaten Tasikmalaya', 'province' => 'Jawa Barat', 'type' => 'regency'],
            ['name' => 'Kota Bandung', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Banjar', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Bekasi', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Bogor', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Cimahi', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Cirebon', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Depok', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Sukabumi', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Kota Tasikmalaya', 'province' => 'Jawa Barat', 'type' => 'city'],

            // Jawa Tengah
            ['name' => 'Kabupaten Banjarnegara', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Banyumas', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Batang', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Blora', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Boyolali', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Brebes', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Cilacap', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Demak', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Grobogan', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Jepara', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Karanganyar', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Kebumen', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Kendal', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Klaten', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Kudus', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Magelang', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Pati', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Pekalongan', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Pemalang', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Purbalingga', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Purworejo', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Rembang', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Semarang', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Sragen', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Sukoharjo', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Tegal', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Temanggung', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Wonogiri', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kabupaten Wonosobo', 'province' => 'Jawa Tengah', 'type' => 'regency'],
            ['name' => 'Kota Magelang', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Kota Pekalongan', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Kota Salatiga', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Kota Semarang', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Kota Surakarta', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Kota Tegal', 'province' => 'Jawa Tengah', 'type' => 'city'],

            // DI Yogyakarta
            ['name' => 'Kabupaten Bantul', 'province' => 'DI Yogyakarta', 'type' => 'regency'],
            ['name' => 'Kabupaten Gunungkidul', 'province' => 'DI Yogyakarta', 'type' => 'regency'],
            ['name' => 'Kabupaten Kulon Progo', 'province' => 'DI Yogyakarta', 'type' => 'regency'],
            ['name' => 'Kabupaten Sleman', 'province' => 'DI Yogyakarta', 'type' => 'regency'],
            ['name' => 'Kota Yogyakarta', 'province' => 'DI Yogyakarta', 'type' => 'city'],

            // Jawa Timur
            ['name' => 'Kabupaten Bangkalan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Banyuwangi', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Blitar', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Bojonegoro', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Bondowoso', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Gresik', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Jember', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Jombang', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Kediri', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Lamongan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Lumajang', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Madiun', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Magetan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Malang', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Mojokerto', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Nganjuk', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Ngawi', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Pacitan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Pamekasan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Pasuruan', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Ponorogo', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Probolinggo', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Sampang', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Sidoarjo', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Situbondo', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Sumenep', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Trenggalek', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Tuban', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kabupaten Tulungagung', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Kota Batu', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Blitar', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Kediri', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Madiun', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Malang', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Mojokerto', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Pasuruan', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Probolinggo', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Kota Surabaya', 'province' => 'Jawa Timur', 'type' => 'city'],
        ];

        foreach ($cities as $city) {
            City::updateOrCreate(
                ['name' => $city['name'], 'province' => $city['province']],
                ['type' => $city['type']],
            );
        }
    }
}
