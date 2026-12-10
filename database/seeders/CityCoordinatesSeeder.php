<?php

namespace Database\Seeders;

use App\Models\City;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Mengisi koordinat pusat kota besar yang dipakai sebagai marker peta.
 *
 * Nama kota di database bisa memakai prefix "Kota"/"Kabupaten" atau tidak,
 * jadi pencocokan dilakukan pada nama yang sudah dinormalisasi.
 */
class CityCoordinatesSeeder extends Seeder
{
    public function run(): void
    {
        $coordinates = [
            'Jakarta Pusat' => [-6.1805, 106.8284],
            'Jakarta Selatan' => [-6.2615, 106.8106],
            'Jakarta Timur' => [-6.2250, 106.9004],
            'Jakarta Barat' => [-6.1683, 106.7588],
            'Jakarta Utara' => [-6.1214, 106.7740],
            'Bandung' => [-6.9175, 107.6191],
            'Bogor' => [-6.5950, 106.8166],
            'Bekasi' => [-6.2383, 106.9756],
            'Depok' => [-6.4025, 106.7942],
            'Semarang' => [-6.9667, 110.4167],
            'Surakarta' => [-7.5755, 110.8243],
            'Yogyakarta' => [-7.7971, 110.3705],
            'Surabaya' => [-7.2575, 112.7521],
            'Malang' => [-7.9666, 112.6326],
            'Sidoarjo' => [-7.4478, 112.7183],
            'Denpasar' => [-8.6705, 115.2126],
            'Medan' => [3.5952, 98.6722],
            'Padang' => [-0.9471, 100.4172],
            'Palembang' => [-2.9761, 104.7754],
            'Pekanbaru' => [0.5071, 101.4478],
            'Banjarmasin' => [-3.3186, 114.5944],
            'Samarinda' => [-0.5022, 117.1536],
            'Makassar' => [-5.1477, 119.4327],
            'Manado' => [1.4748, 124.8421],
            'Jayapura' => [-2.5916, 140.6690],
        ];

        foreach ($coordinates as $name => [$latitude, $longitude]) {
            $normalized = Str::lower(preg_replace('/^(kota|kabupaten|kab\.)\s+/i', '', $name));

            City::query()
                ->whereRaw('LOWER(TRIM(name)) = ?', [$normalized])
                ->orWhereRaw("LOWER(TRIM(REPLACE(REPLACE(name, 'Kota ', ''), 'Kabupaten ', ''))) = ?", [$normalized])
                ->update([
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ]);
        }
    }
}
