<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class CategorySeeder extends Seeder
{
    /**
     * Kategori utama beserta sub-kategori, mengikuti gaya kategorisasi marketplace task.
     */
    public function run(): void
    {
        $categories = [
            'Desain & Kreatif' => [
                'Desain Grafis', 'UI/UX Design', 'Ilustrasi', 'Logo & Branding', 'Presentasi',
            ],
            'Development & IT' => [
                'Web Development', 'Mobile App', 'Backend & API', 'Data Science', 'DevOps',
            ],
            'Konten & Pemasaran' => [
                'Social Media', 'SEO', 'Content Writing', 'Digital Ads', 'Email Marketing',
            ],
            'Bisnis & Keuangan' => [
                'Akuntansi', 'Konsultasi Bisnis', 'Analisis Keuangan', 'Legal',
            ],
            'Writing & Terjemahan' => [
                'Artikel Blog', 'Copywriting', 'Terjemahan', 'Proofreading',
            ],
            'Video & Animasi' => [
                'Animasi 2D/3D', 'Motion Graphics', 'Video Editing',
            ],
            'Fotografi' => [
                'Product Photography', 'Wedding Photography', 'Aerial Photography',
            ],
            'Pendidikan & Tutorial' => [
                'Private Tutor', 'Kursus Online', 'Konsultasi Akademik',
            ],
            'Musik & Audio' => [
                'Voice Over', 'Produksi Musik', 'Sound Design', 'Mixing & Mastering',
            ],
            'Instalasi & Perawatan' => [
                'Instalasi AC & Genset', 'Perawatan Bangunan', 'Instalasi Listrik',
            ],
        ];

        $sortOrder = 0;

        foreach ($categories as $parentName => $children) {
            $parent = Category::updateOrCreate(
                ['slug' => Str::slug($parentName)],
                [
                    'parent_id' => null,
                    'name' => $parentName,
                    'icon' => null,
                    'sort_order' => $sortOrder++,
                    'is_active' => true,
                ],
            );

            foreach ($children as $childName) {
                Category::updateOrCreate(
                    ['slug' => Str::slug($parentName).'-'.Str::slug($childName)],
                    [
                        'parent_id' => $parent->id,
                        'name' => $childName,
                        'icon' => null,
                        'sort_order' => $sortOrder++,
                        'is_active' => true,
                    ],
                );
            }
        }
    }
}
