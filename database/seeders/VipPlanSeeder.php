<?php

namespace Database\Seeders;

use App\Models\AudioCodec;
use App\Models\VipPlan;
use Illuminate\Database\Seeder;

class VipPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        VipPlan::firstOrCreate(
            ['slug' => 'standart-uye'],
            [
                'name' => 'Standart Üye',
                'badge' => null,
                'monthly_price' => 0,
                'yearly_price' => 0,
                'currency' => 'TRY',
                'is_lifetime' => false,
                'is_active' => true,
                'is_popular' => false,
                'sort_order' => 1,
                'description' => 'Temel Türkçe ses arşivi için ücretsiz başlangıç paketi.',
                'features' => [
                    'Günlük 3 Türkçe ses indirme limiti',
                    'Standart hız (AC3 / AAC formatları)',
                    '15 saniye indirme bekleme süresi',
                ],
            ]
        );

        $goldCodecIds = AudioCodec::whereIn('name', [
            'AC3',
            'E-AC3',
            'AAC',
            'AAC-LC',
            'DTS',
            'FLAC',
            'MP3',
            'Opus',
        ])->pluck('id')->all();

        $goldPlan = VipPlan::updateOrCreate(
            ['slug' => 'vip-altin'],
            [
                'name' => 'V.I.P Altın Üyelik',
                'badge' => 'EKONOMİK',
                'monthly_price' => 0,
                'yearly_price' => 1500,
                'pricing_options' => [
                    '1' => null,
                    '3' => null,
                    '6' => null,
                    '12' => 1500,
                    'lifetime' => null,
                ],
                'cycle_overrides' => [],
                'currency' => 'TRY',
                'duration_days' => 365,
                'is_lifetime' => false,
                'billing_cycle_mode' => 'anniversary',
                'allow_rollover' => false,
                'priority_level' => 10,
                'queue_name' => 'vip_convert',
                'all_codecs_allowed' => false,
                'allowed_channels' => ['2.0', '5.1'],
                'daily_convert_limit' => null,
                'weekly_convert_limit' => null,
                'monthly_convert_limit' => null,
                'daily_request_limit' => null,
                'weekly_request_limit' => null,
                'monthly_request_limit' => null,
                'daily_download_limit' => null,
                'monthly_download_limit' => null,
                'monthly_zip_limit' => null,
                'daily_zip_download_limit' => null,
                'monthly_zip_download_limit' => null,
                'concurrent_convert_limit' => 2,
                'max_file_size_mb' => null,
                'min_bitrate_kbps' => null,
                'max_bitrate_kbps' => null,
                'description' => 'Orijinal Türkçe 5.1 ses dosyaları, belgesel ve dizi kategorilerine günlük mesaj sınırı olmadan tam erişim.',
                'features' => [],
                'is_popular' => false,
                'is_active' => true,
                'sort_order' => 2,
            ]
        );
        if (count($goldCodecIds) > 0) {
            $goldPlan->audioCodecs()->sync($goldCodecIds);
        }
        $goldPlan->update(['features' => $goldPlan->load('audioCodecs')->buildDynamicFeatures('12')]);

        $diamondPlan = VipPlan::updateOrCreate(
            ['slug' => 'vip-elmas'],
            [
                'name' => 'V.I.P Elmas Üyelik',
                'badge' => 'EN POPÜLER',
                'monthly_price' => 0,
                'yearly_price' => 5000,
                'pricing_options' => [
                    '1' => null,
                    '3' => null,
                    '6' => 2000,
                    '12' => 5000,
                    'lifetime' => null,
                ],
                'cycle_overrides' => [
                    '6' => [
                        'daily_download_limit' => 5,
                        'daily_request_limit' => 5,
                        'all_codecs_allowed' => true,
                    ],
                ],
                'currency' => 'TRY',
                'duration_days' => 365,
                'is_lifetime' => false,
                'billing_cycle_mode' => 'anniversary',
                'allow_rollover' => false,
                'priority_level' => 20,
                'queue_name' => 'vip_convert',
                'all_codecs_allowed' => true,
                'allowed_channels' => null,
                'daily_convert_limit' => null,
                'weekly_convert_limit' => null,
                'monthly_convert_limit' => null,
                'daily_request_limit' => null,
                'weekly_request_limit' => null,
                'monthly_request_limit' => null,
                'daily_download_limit' => null,
                'monthly_download_limit' => null,
                'monthly_zip_limit' => null,
                'daily_zip_download_limit' => null,
                'monthly_zip_download_limit' => null,
                'concurrent_convert_limit' => 3,
                'max_file_size_mb' => null,
                'min_bitrate_kbps' => null,
                'max_bitrate_kbps' => null,
                'description' => 'DTS-HD MA, TrueHD Atmos 7.1 ve E-AC3 1536Kbps dahil tüm işlenmiş (Restruction) içeriklere tam erişim. Taksit: 1000₺ x 5 Ay (48 saatte 5 mesaj sınırı).',
                'features' => [],
                'is_popular' => true,
                'is_active' => true,
                'sort_order' => 3,
            ]
        );
        $diamondPlan->update(['features' => $diamondPlan->buildDynamicFeatures('12')]);

        $lifetimeLimitedPlan = VipPlan::updateOrCreate(
            ['slug' => 'vip-lifetime-limitli'],
            [
                'name' => 'V.I.P Lifetime Limitli',
                'badge' => 'ÖMÜR BOYU · LİMİTLİ',
                'monthly_price' => 0,
                'yearly_price' => 4000,
                'pricing_options' => [
                    '1' => null,
                    '3' => null,
                    '6' => null,
                    '12' => null,
                    'lifetime' => 4000,
                ],
                'cycle_overrides' => [
                    'lifetime' => [
                        'daily_download_limit' => 10,
                        'daily_request_limit' => 10,
                        'all_codecs_allowed' => true,
                    ],
                ],
                'currency' => 'TRY',
                'duration_days' => null,
                'is_lifetime' => true,
                'billing_cycle_mode' => 'anniversary',
                'allow_rollover' => false,
                'priority_level' => 25,
                'queue_name' => 'vip_convert',
                'all_codecs_allowed' => true,
                'allowed_channels' => null,
                'daily_convert_limit' => null,
                'weekly_convert_limit' => null,
                'monthly_convert_limit' => null,
                'daily_request_limit' => 10,
                'weekly_request_limit' => null,
                'monthly_request_limit' => null,
                'daily_download_limit' => 10,
                'monthly_download_limit' => null,
                'monthly_zip_limit' => null,
                'daily_zip_download_limit' => null,
                'monthly_zip_download_limit' => null,
                'concurrent_convert_limit' => 3,
                'max_file_size_mb' => null,
                'min_bitrate_kbps' => null,
                'max_bitrate_kbps' => null,
                'description' => 'Sitemizdeki tüm ses kategorilerine ve gelecekte eklenecek tüm içeriklere günlük 10 mesaj sınırı ile ömür boyu erişim.',
                'features' => [],
                'is_popular' => false,
                'is_active' => true,
                'sort_order' => 4,
            ]
        );
        $lifetimeLimitedPlan->update(['features' => $lifetimeLimitedPlan->buildDynamicFeatures('lifetime')]);

        $lifetimePlan = VipPlan::updateOrCreate(
            ['slug' => 'vip-lifetime'],
            [
                'name' => 'V.I.P Lifetime',
                'badge' => 'SINIRSIZ · ÖMÜR BOYU',
                'monthly_price' => 0,
                'yearly_price' => 8000,
                'pricing_options' => [
                    '1' => null,
                    '3' => null,
                    '6' => null,
                    '12' => null,
                    'lifetime' => 8000,
                ],
                'cycle_overrides' => [],
                'currency' => 'TRY',
                'duration_days' => null,
                'is_lifetime' => true,
                'billing_cycle_mode' => 'anniversary',
                'allow_rollover' => false,
                'priority_level' => 30,
                'queue_name' => 'vip_convert',
                'all_codecs_allowed' => true,
                'allowed_channels' => null,
                'daily_convert_limit' => null,
                'weekly_convert_limit' => null,
                'monthly_convert_limit' => null,
                'daily_request_limit' => null,
                'weekly_request_limit' => null,
                'monthly_request_limit' => null,
                'daily_download_limit' => null,
                'monthly_download_limit' => null,
                'monthly_zip_limit' => null,
                'daily_zip_download_limit' => null,
                'monthly_zip_download_limit' => null,
                'concurrent_convert_limit' => 5,
                'max_file_size_mb' => null,
                'min_bitrate_kbps' => null,
                'max_bitrate_kbps' => null,
                'description' => 'Sitemizdeki tüm ses kategorilerine ve gelecekte eklenecek tüm içeriklere ömür boyu sınırsız erişim. Taksit: 2000₺ x 4 Ay (48 saatte 5 mesaj sınırı).',
                'features' => [],
                'is_popular' => false,
                'is_active' => true,
                'sort_order' => 5,
            ]
        );
        $lifetimePlan->update(['features' => $lifetimePlan->buildDynamicFeatures('lifetime')]);
    }
}
