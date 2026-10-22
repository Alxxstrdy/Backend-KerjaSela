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
            ['name' => 'Jakarta Pusat', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Jakarta Selatan', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Jakarta Timur', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Jakarta Barat', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Jakarta Utara', 'province' => 'DKI Jakarta', 'type' => 'city'],
            ['name' => 'Bandung', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Bogor', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Bekasi', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Depok', 'province' => 'Jawa Barat', 'type' => 'city'],
            ['name' => 'Semarang', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Surakarta', 'province' => 'Jawa Tengah', 'type' => 'city'],
            ['name' => 'Yogyakarta', 'province' => 'DI Yogyakarta', 'type' => 'city'],
            ['name' => 'Surabaya', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Malang', 'province' => 'Jawa Timur', 'type' => 'city'],
            ['name' => 'Sidoarjo', 'province' => 'Jawa Timur', 'type' => 'regency'],
            ['name' => 'Denpasar', 'province' => 'Bali', 'type' => 'city'],
            ['name' => 'Medan', 'province' => 'Sumatera Utara', 'type' => 'city'],
            ['name' => 'Padang', 'province' => 'Sumatera Barat', 'type' => 'city'],
            ['name' => 'Palembang', 'province' => 'Sumatera Selatan', 'type' => 'city'],
            ['name' => 'Pekanbaru', 'province' => 'Riau', 'type' => 'city'],
            ['name' => 'Banjarmasin', 'province' => 'Kalimantan Selatan', 'type' => 'city'],
            ['name' => 'Samarinda', 'province' => 'Kalimantan Timur', 'type' => 'city'],
            ['name' => 'Makassar', 'province' => 'Sulawesi Selatan', 'type' => 'city'],
            ['name' => 'Manado', 'province' => 'Sulawesi Utara', 'type' => 'city'],
            ['name' => 'Jayapura', 'province' => 'Papua', 'type' => 'city'],
        ];

        foreach ($cities as $city) {
            City::updateOrCreate(
                ['name' => $city['name'], 'province' => $city['province']],
                ['type' => $city['type']],
            );
        }
    }
}
