<?php

namespace Database\Seeders;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\DownloadLog;
use App\Models\Favorite;
use App\Models\MediaItem;
use App\Models\SupportRequest;
use App\Models\User;
use App\Models\VipPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class TsiDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Users
        $yuki = User::updateOrCreate(
            ['email' => 'yuki@turkcesesindir.com'],
            [
                'name' => 'Yuki R.',
                'password' => Hash::make('password123'),
                'role' => 'user',
                'vip_plan' => 'Premium',
                'vip_expires_at' => now()->addYear(),
                'avatar_url' => '/assets/images/d504ae5316acbd04.png',
                'auto_extract' => true,
                'cdn_server' => 'İstanbul / Avrupa CDN',
            ]
        );

        User::updateOrCreate(
            ['email' => 'admin@turkcesesindir.com'],
            [
                'name' => 'TSI Yönetici',
                'password' => Hash::make('admin123'),
                'role' => 'admin',
                'is_super_admin' => true,
                'admin_status' => 'active',
                'hierarchy_level' => 100,
                'vip_plan' => 'VIP Stüdyo',
                'vip_expires_at' => now()->addYears(2),
                'avatar_url' => '/assets/images/d504ae5316acbd04.png',
            ]
        );

        User::updateOrCreate(
            ['email' => 'uye@turkcesesindir.com'],
            [
                'name' => 'Ahmet K.',
                'password' => Hash::make('uye123'),
                'role' => 'user',
                'vip_plan' => 'Standart Üye',
                'avatar_url' => '/assets/images/d504ae5316acbd04.png',
            ]
        );

        // 2. Media Items (Published Movies & Series)
        $httyd = MediaItem::updateOrCreate(
            ['slug' => 'how-to-train-your-dragon-2025'],
            [
                'title' => 'How to Train Your Dragon',
                'type' => 'movie',
                'release_year' => '2025',
                'duration_text' => '1s 56dk',
                'runtime_minutes' => 116,
                'genres' => ['Aksiyon', 'Fantastik', 'Macera', 'Popüler'],
                'imdb_rating' => 8.8,
                'imdb_id' => 'tt26743210',
                'director_or_creators' => 'Dean DeBlois',
                'writers' => 'Dean DeBlois, Cressida Cowell',
                'cast_list' => [
                    ['name' => 'Mason Thames', 'character' => 'Hiccup'],
                    ['name' => 'Nico Parker', 'character' => 'Astrid'],
                    ['name' => 'Gerard Butler', 'character' => 'Stoick the Vast'],
                    ['name' => 'Nick Frost', 'character' => 'Gobber the Belch'],
                    ['name' => 'Julian Dennison', 'character' => 'Fishlegs Ingerman'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '485 MB',
                'poster_url' => '/assets/images/84c0ec94d6e945da.png',
                'backdrop_url' => '/assets/images/84c0ec94d6e945da.png',
                'trailer_duration' => '2:30',
                'description' => 'BluRay, Remux ve WEB-DL sürümleriyle tam senkronlu stüdyo kaydı Türkçe dublaj ses dosyası. Zorunlu (Forced) Türkçe altyazı pakete dahildir.',
                'dubbing_studio' => 'İmaj Stüdyoları',
                'sync_team' => 'TSI Arşiv Ekibi',
                'compatible_releases' => 'SparkS, FLUX, FGT',
                'forced_subtitle' => 'Forced .SRT Dahil',
                'verification_status' => 'CRC32 Onaylı • Temiz',
                'download_count' => 14200,
                'is_featured' => true,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $lilo = MediaItem::updateOrCreate(
            ['slug' => 'lilo-and-stitch-tr'],
            [
                'title' => 'Lilo & Stitch (TR)',
                'type' => 'movie',
                'release_year' => '2025',
                'duration_text' => '1s 48dk',
                'runtime_minutes' => 108,
                'genres' => ['Komedi', 'Macera', 'Aksiyon', 'Popüler'],
                'imdb_rating' => 7.2,
                'imdb_id' => 'tt11655566',
                'director_or_creators' => 'Dean Fleischer Camp',
                'writers' => 'Chris Kekaniokalani Bright, Mike Van Waes',
                'cast_list' => [
                    ['name' => 'Maia Kealoha', 'character' => 'Lilo Pelekai'],
                    ['name' => 'Sydney Agudong', 'character' => 'Nani Pelekai'],
                    ['name' => 'Chris Sanders', 'character' => 'Stitch (Ses)'],
                    ['name' => 'Zach Galifianakis', 'character' => 'Dr. Jumba Jookiba'],
                    ['name' => 'Billy Magnussen', 'character' => 'Agent Pleakley'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'AC3 5.1',
                'file_size_text' => '390 MB',
                'poster_url' => '/assets/images/fde3ed706c13a7d9.png',
                'backdrop_url' => '/assets/images/fde3ed706c13a7d9.png',
                'trailer_duration' => '2:10',
                'description' => 'Disney+ ve BluRay sürümleriyle tam senkronlu stüdyo kaydı Türkçe dublaj ses paketi.',
                'download_count' => 6850,
                'is_featured' => false,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $straume = MediaItem::updateOrCreate(
            ['slug' => 'straume-tr'],
            [
                'title' => 'Straume (TR)',
                'type' => 'movie',
                'release_year' => '2024',
                'duration_text' => '1s 25dk',
                'genres' => ['Drama', 'Macera', 'Popüler'],
                'imdb_rating' => 7.9,
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '340 MB',
                'poster_url' => '/assets/images/56ca3981c8fc24a9.png',
                'backdrop_url' => '/assets/images/56ca3981c8fc24a9.png',
                'trailer_duration' => '1:55',
                'description' => 'Oscar ödüllü animasyon için yüksek kaliteli stüdyo ses miksajı.',
                'download_count' => 7420,
                'is_featured' => false,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $mi = MediaItem::updateOrCreate(
            ['slug' => 'mission-impossible-tr'],
            [
                'title' => 'Mission: Impossible',
                'type' => 'movie',
                'release_year' => '2025',
                'duration_text' => '2s 43dk',
                'runtime_minutes' => 163,
                'genres' => ['Aksiyon', 'Suç', 'Popüler'],
                'imdb_rating' => 8.2,
                'imdb_id' => 'tt9603208',
                'director_or_creators' => 'Christopher McQuarrie',
                'writers' => 'Erik Jendresen, Christopher McQuarrie',
                'cast_list' => [
                    ['name' => 'Tom Cruise', 'character' => 'Ethan Hunt'],
                    ['name' => 'Hayley Atwell', 'character' => 'Grace'],
                    ['name' => 'Ving Rhames', 'character' => 'Luther Stickell'],
                    ['name' => 'Simon Pegg', 'character' => 'Benji Dunn'],
                    ['name' => 'Vanessa Kirby', 'character' => 'Alanna Mitsopolis'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'DTS-HD',
                'file_size_text' => '1.1 GB',
                'poster_url' => '/assets/images/69e383677fb21db2.png',
                'backdrop_url' => '/assets/images/69e383677fb21db2.png',
                'trailer_duration' => '2:45',
                'description' => 'IMAX ve Remux sürümlerle birebir senkronlu kayıpsız DTS-HD MA Türkçe dublaj ses dosyası.',
                'download_count' => 9400,
                'is_featured' => true,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $mufasa = MediaItem::updateOrCreate(
            ['slug' => 'mufasa-the-lion-king'],
            [
                'title' => 'Mufasa: The Lion King',
                'type' => 'movie',
                'release_year' => '2024',
                'duration_text' => '1s 58dk',
                'genres' => ['Macera', 'Drama', 'Aksiyon'],
                'imdb_rating' => 6.6,
                'fps' => '23.976 FPS',
                'primary_format' => 'AC3 5.1',
                'file_size_text' => '420 MB',
                'poster_url' => '/assets/images/84c0ec94d6e945da.png',
                'backdrop_url' => '/assets/images/84c0ec94d6e945da.png',
                'trailer_duration' => '2:18',
                'description' => 'Şarkı çevirileri ve zorunlu altyazıları içeren tam Türkçe ses paketi.',
                'download_count' => 5310,
                'is_featured' => false,
                'is_trending' => false,
                'status' => 'published',
            ]
        );

        $dune2 = MediaItem::updateOrCreate(
            ['slug' => 'dune-part-two-tr'],
            [
                'title' => 'Dune: Part Two (TR)',
                'type' => 'movie',
                'release_year' => '2024',
                'duration_text' => '2s 46dk',
                'runtime_minutes' => 166,
                'genres' => ['Aksiyon', 'Fantastik', 'Drama', 'Popüler'],
                'imdb_rating' => 8.5,
                'imdb_id' => 'tt15239678',
                'director_or_creators' => 'Denis Villeneuve',
                'writers' => 'Denis Villeneuve, Jon Spaihts',
                'cast_list' => [
                    ['name' => 'Timothée Chalamet', 'character' => 'Paul Atreides'],
                    ['name' => 'Zendaya', 'character' => 'Chani'],
                    ['name' => 'Rebecca Ferguson', 'character' => 'Lady Jessica'],
                    ['name' => 'Javier Bardem', 'character' => 'Stilgar'],
                    ['name' => 'Austin Butler', 'character' => 'Feyd-Rautha'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '610 MB',
                'poster_url' => '/assets/images/a9350d4af42e4a15.png',
                'backdrop_url' => '/assets/images/a9350d4af42e4a15.png',
                'trailer_duration' => '3:02',
                'description' => 'Paul Atreides, ailesini yok eden komploculardan intikam almak için Chani ve Fremen halkıyla birleşir; hayatının aşkı ile evrenin kaderi arasında bir seçim yapmak zorundadır.',
                'compatible_releases' => 'SPARKS, FLUX, FGT, Framestor',
                'download_count' => 11800,
                'is_featured' => true,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $br2049 = MediaItem::updateOrCreate(
            ['slug' => 'blade-runner-2049'],
            [
                'title' => 'Blade Runner 2049',
                'type' => 'movie',
                'release_year' => '2017',
                'duration_text' => '2s 44dk',
                'runtime_minutes' => 164,
                'genres' => ['Fantastik', 'Suç', 'Drama'],
                'imdb_rating' => 8.0,
                'imdb_id' => 'tt1856101',
                'director_or_creators' => 'Denis Villeneuve',
                'writers' => 'Hampton Fancher, Michael Green',
                'cast_list' => [
                    ['name' => 'Ryan Gosling', 'character' => 'K'],
                    ['name' => 'Harrison Ford', 'character' => 'Rick Deckard'],
                    ['name' => 'Ana de Armas', 'character' => 'Joi'],
                    ['name' => 'Sylvia Hoeks', 'character' => 'Luv'],
                    ['name' => 'Jared Leto', 'character' => 'Niander Wallace'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'DTS-HD',
                'file_size_text' => '1.1 GB',
                'poster_url' => '/assets/images/6f24cbcc9d079b93.png',
                'backdrop_url' => '/assets/images/6f24cbcc9d079b93.png',
                'trailer_duration' => '2:24',
                'description' => '4K UHD BluRay Remux ile tam senkronlu yüksek bit hızlı Türkçe ses paketi.',
                'download_count' => 8900,
                'is_featured' => true,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        $martian = MediaItem::updateOrCreate(
            ['slug' => 'the-martian-tr'],
            [
                'title' => 'The Martian (TR)',
                'type' => 'movie',
                'release_year' => '2015',
                'duration_text' => '2s 24dk',
                'genres' => ['Macera', 'Drama'],
                'imdb_rating' => 8.0,
                'fps' => '23.976 FPS',
                'primary_format' => 'AC3 5.1',
                'file_size_text' => '410 MB',
                'poster_url' => '/assets/images/a9350d4af42e4a15.png',
                'backdrop_url' => '/assets/images/a9350d4af42e4a15.png',
                'trailer_duration' => '2:35',
                'description' => 'Extended ve Theatrical sürümler için ayrı senkronlanmış AC3 5.1 Türkçe dublaj.',
                'download_count' => 6120,
                'is_featured' => false,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        // Series: Arcane
        $arcane = MediaItem::updateOrCreate(
            ['slug' => 'arcane-league-of-legends'],
            [
                'title' => 'Arcane: League of Legends',
                'type' => 'series',
                'release_year' => '2021–2024',
                'duration_text' => '2 Sezon • 18 Bölüm',
                'runtime_minutes' => 41,
                'genres' => ['Aksiyon', 'Fantastik', 'Drama', 'Popüler'],
                'imdb_rating' => 9.0,
                'imdb_id' => 'tt11126994',
                'director_or_creators' => 'Christian Linke, Alex Yee',
                'writers' => 'Christian Linke, Ash Brannon',
                'cast_list' => [
                    ['name' => 'Hailee Steinfeld', 'character' => 'Vi (Ses)'],
                    ['name' => 'Ella Purnell', 'character' => 'Jinx (Ses)'],
                    ['name' => 'Kevin Alejandro', 'character' => 'Jayce Talis (Ses)'],
                    ['name' => 'Katie Leung', 'character' => 'Caitlyn Kiramman (Ses)'],
                    ['name' => 'Jason Spisak', 'character' => 'Silco (Ses)'],
                ],
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '2.42 GB',
                'poster_url' => '/assets/images/56ca3981c8fc24a9.png',
                'backdrop_url' => '/assets/images/56ca3981c8fc24a9.png',
                'trailer_duration' => '2:15',
                'description' => 'Ütopik Piltover ile yeraltı şehri Zaun arasındaki gerilimde iki kız kardeşin karşı karşıya gelişi. Tüm bölümler NF WEB-DL sürümleriyle tam senkron Türkçe ses içerir.',
                'dubbing_studio' => 'Saran Digital Studios',
                'sync_team' => 'TSI Arşiv Ekibi',
                'compatible_releases' => 'NF WEB-DL / BluRay',
                'forced_subtitle' => '9x Forced .SRT Dahil',
                'verification_status' => 'CRC32 Onaylı • Temiz',
                'download_count' => 15400,
                'is_featured' => true,
                'is_trending' => true,
                'status' => 'published',
            ]
        );

        // Coming Soon items
        MediaItem::updateOrCreate(
            ['slug' => 'avatar-fire-and-ash-tr'],
            [
                'title' => 'Avatar: Fire and Ash (Türkçe Dublaj)',
                'type' => 'movie',
                'release_year' => '2025',
                'genres' => ['Aksiyon', 'Fantastik', 'Macera'],
                'imdb_rating' => 8.9,
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '640 MB',
                'poster_url' => '/assets/images/8b6f1e0273db165d.png',
                'backdrop_url' => '/assets/images/8b6f1e0273db165d.png',
                'trailer_duration' => '2:40',
                'description' => 'Sinema & dijital sürüm sonrası 23.976 FPS BluRay ve WEB-DL sürümleriyle tam uyumlu EAC3 5.1 Türkçe ses paketi eklenecektir.',
                'release_badge' => 'SENKRON HAZIRLANIYOR • ARALIK 2025',
                'is_featured' => true,
                'status' => 'coming_soon',
            ]
        );

        MediaItem::updateOrCreate(
            ['slug' => 'dune-messiah-tr'],
            [
                'title' => 'Dune: Messiah (TR)',
                'type' => 'movie',
                'release_year' => '2026',
                'genres' => ['Fantastik', 'Drama'],
                'imdb_rating' => 8.7,
                'fps' => '23.976 FPS',
                'primary_format' => 'EAC3 5.1',
                'file_size_text' => '590 MB',
                'poster_url' => '/assets/images/a9350d4af42e4a15.png',
                'backdrop_url' => '/assets/images/a9350d4af42e4a15.png',
                'release_badge' => 'Senkron Planlandı • 2026',
                'status' => 'coming_soon',
            ]
        );

        MediaItem::updateOrCreate(
            ['slug' => 'blade-runner-2099'],
            [
                'title' => 'Blade Runner: 2099',
                'type' => 'series',
                'release_year' => '2026',
                'genres' => ['Fantastik', 'Suç'],
                'imdb_rating' => 8.4,
                'fps' => '23.976 FPS',
                'primary_format' => 'DTS-HD MA',
                'file_size_text' => 'Dizi Paketi',
                'poster_url' => '/assets/images/56ca3981c8fc24a9.png',
                'backdrop_url' => '/assets/images/56ca3981c8fc24a9.png',
                'release_badge' => 'Stüdyo Kaydı • 2026',
                'status' => 'coming_soon',
            ]
        );

        MediaItem::updateOrCreate(
            ['slug' => 'how-to-train-your-dragon-2-tr'],
            [
                'title' => 'How to Train Your Dragon 2',
                'type' => 'movie',
                'release_year' => '2027',
                'genres' => ['Aksiyon', 'Fantastik'],
                'imdb_rating' => 8.3,
                'fps' => '23.976 FPS',
                'primary_format' => 'AC3 5.1',
                'file_size_text' => 'BluRay Uyumlu',
                'poster_url' => '/assets/images/84c0ec94d6e945da.png',
                'backdrop_url' => '/assets/images/84c0ec94d6e945da.png',
                'release_badge' => 'Takvimde • 2027',
                'status' => 'coming_soon',
            ]
        );

        // 3. Audio Tracks for How to Train Your Dragon
        $httydTracks = [
            ['title' => 'EAC3 5.1 (640 kbps)', 'codec' => 'EAC3', 'channels' => '5.1', 'bitrate' => '640 kbps', 'sample_rate' => '48 kHz', 'fps' => '23.976 FPS', 'source_release' => 'BluRay', 'file_size_text' => '485 MB', 'file_name' => 'httyd_tr_master.eac3'],
            ['title' => 'AC3 5.1 (448 kbps)', 'codec' => 'AC3', 'channels' => '5.1', 'bitrate' => '448 kbps', 'sample_rate' => '48 kHz', 'fps' => '24.000 FPS', 'source_release' => 'WEB-DL', 'file_size_text' => '340 MB', 'file_name' => 'httyd_tr_webdl.ac3'],
            ['title' => 'DTS-HD MA 5.1', 'codec' => 'DTS-HD MA', 'channels' => '5.1', 'bitrate' => '2100 kbps', 'sample_rate' => '48 kHz', 'fps' => '23.976 FPS', 'source_release' => 'Remux Kayıpsız', 'file_size_text' => '1.42 GB', 'file_name' => 'httyd_tr_remux.dts'],
            ['title' => 'AAC 2.0 Stereo', 'codec' => 'AAC', 'channels' => '2.0', 'bitrate' => '192 kbps', 'sample_rate' => '48 kHz', 'fps' => '23.976 FPS', 'source_release' => 'Tüm Sürümler', 'file_size_text' => '165 MB', 'file_name' => 'httyd_tr_stereo.aac'],
        ];
        foreach ($httydTracks as $t) {
            AudioTrack::updateOrCreate(
                ['media_item_id' => $httyd->id, 'file_name' => $t['file_name']],
                $t
            );
        }

        // Tracks for other movies
        foreach ([$lilo, $straume, $mi, $mufasa, $dune2, $br2049, $martian] as $movie) {
            AudioTrack::updateOrCreate(
                ['media_item_id' => $movie->id, 'codec' => 'EAC3'],
                [
                    'title' => $movie->primary_format.' (640 kbps)',
                    'channels' => '5.1',
                    'bitrate' => '640 kbps',
                    'sample_rate' => '48 kHz',
                    'fps' => $movie->fps,
                    'source_release' => 'BluRay',
                    'file_size_text' => $movie->file_size_text,
                    'file_name' => $movie->slug.'_tr.eac3',
                ]
            );
            AudioTrack::updateOrCreate(
                ['media_item_id' => $movie->id, 'codec' => 'AC3'],
                [
                    'title' => 'AC3 5.1 (448 kbps)',
                    'channels' => '5.1',
                    'bitrate' => '448 kbps',
                    'sample_rate' => '48 kHz',
                    'fps' => '24.000 FPS',
                    'source_release' => 'WEB-DL',
                    'file_size_text' => '340 MB',
                    'file_name' => $movie->slug.'_tr.ac3',
                ]
            );
        }

        // Episodes for Arcane (Season 1 & Season 2)
        $s1Episodes = [
            ['ep' => 1, 'title' => 'Welcome to the Playground', 'min' => 43, 'size' => '295 MB', 'imdb' => 8.5],
            ['ep' => 2, 'title' => 'Some Mysteries Are Better Left Unsolved', 'min' => 40, 'size' => '275 MB', 'imdb' => 8.4],
            ['ep' => 3, 'title' => 'The Base Violence Necessary for Change', 'min' => 44, 'size' => '305 MB', 'imdb' => 9.7],
            ['ep' => 4, 'title' => 'Happy Progress Day!', 'min' => 41, 'size' => '282 MB', 'imdb' => 8.6],
            ['ep' => 5, 'title' => 'Everybody Wants to Be My Enemy', 'min' => 42, 'size' => '289 MB', 'imdb' => 8.9],
        ];
        foreach ($s1Episodes as $ep) {
            $code = sprintf('S01.E%02d', $ep['ep']);
            AudioTrack::updateOrCreate(
                ['media_item_id' => $arcane->id, 'episode_code' => $code],
                [
                    'season_number' => 1,
                    'episode_number' => $ep['ep'],
                    'title' => $ep['title'],
                    'codec' => 'EAC3',
                    'channels' => '5.1',
                    'bitrate' => '640 kbps',
                    'sample_rate' => '48 kHz',
                    'fps' => '23.976 FPS',
                    'source_release' => 'NF WEB-DL',
                    'duration_minutes' => $ep['min'],
                    'imdb_rating' => $ep['imdb'],
                    'file_size_text' => $ep['size'],
                    'file_name' => "arcane_{$code}_tr.eac3",
                ]
            );
        }

        $s2Episodes = [
            ['ep' => 1, 'title' => 'Heavy Is the Crown', 'min' => 40, 'size' => '285 MB', 'imdb' => 9.1],
            ['ep' => 2, 'title' => 'Watch It All Burn', 'min' => 39, 'size' => '270 MB', 'imdb' => 9.1],
            ['ep' => 3, 'title' => 'Finally Got the Name Right', 'min' => 41, 'size' => '298 MB', 'imdb' => 9.6],
            ['ep' => 4, 'title' => 'Paint the Town Blue', 'min' => 40, 'size' => '276 MB', 'imdb' => 9.3],
            ['ep' => 5, 'title' => 'Blisters and Bedrock', 'min' => 40, 'size' => '282 MB', 'imdb' => 9.4],
            ['ep' => 6, 'title' => 'The Message Hidden Within the Pattern', 'min' => 42, 'size' => '305 MB', 'imdb' => 9.8],
        ];
        foreach ($s2Episodes as $ep) {
            $code = sprintf('S02.E%02d', $ep['ep']);
            AudioTrack::updateOrCreate(
                ['media_item_id' => $arcane->id, 'episode_code' => $code],
                [
                    'season_number' => 2,
                    'episode_number' => $ep['ep'],
                    'title' => $ep['title'],
                    'codec' => 'EAC3',
                    'channels' => '5.1',
                    'bitrate' => '640 kbps',
                    'sample_rate' => '48 kHz',
                    'fps' => '23.976 FPS',
                    'source_release' => 'NF WEB-DL',
                    'duration_minutes' => $ep['min'],
                    'imdb_rating' => $ep['imdb'],
                    'file_size_text' => $ep['size'],
                    'file_name' => "arcane_{$code}_tr.eac3",
                ]
            );
        }

        // 4. Favorites for Yuki
        foreach ([$httyd, $lilo, $straume, $mi, $mufasa, $dune2, $br2049, $martian, $arcane] as $item) {
            Favorite::firstOrCreate([
                'user_id' => $yuki->id,
                'media_item_id' => $item->id,
            ]);
        }

        // 5. Recent Download Logs
        if (DownloadLog::count() === 0) {
            DownloadLog::create([
                'user_id' => $yuki->id,
                'media_item_id' => $arcane->id,
                'title' => 'Arcane: S1.E6 (TR)',
                'format_label' => 'EAC3 • 380 MB',
                'progress' => 100,
                'poster_url' => '/assets/images/56ca3981c8fc24a9.png',
            ]);
            DownloadLog::create([
                'user_id' => $yuki->id,
                'media_item_id' => $br2049->id,
                'title' => 'Blade Runner 2049',
                'format_label' => 'DTS • 1.1 GB',
                'progress' => 68,
                'poster_url' => '/assets/images/6f24cbcc9d079b93.png',
            ]);
            DownloadLog::create([
                'user_id' => $yuki->id,
                'media_item_id' => $martian->id,
                'title' => 'The Martian (TR)',
                'format_label' => 'AC3 • 410 MB',
                'progress' => 100,
                'poster_url' => '/assets/images/a9350d4af42e4a15.png',
            ]);
        }

        // 6. Active FFmpeg Conversion Job
        if (ConversionJob::count() === 0) {
            ConversionJob::create([
                'user_id' => $yuki->id,
                'source_title' => 'Dune_Part_Two_TR.eac3',
                'source_file' => 'dune_part_two_tr.eac3',
                'target_codec' => 'DTS',
                'channels' => '5.1 Surround',
                'bitrate' => '768 kbps',
                'sample_rate' => '48 kHz',
                'fps_sync' => 'Orijinal 23.976',
                'delay_ms' => 0,
                'loudnorm' => true,
                'center_boost_db' => 2.0,
                'ffmpeg_command' => 'ffmpeg -i dune_part_two_tr.eac3 -c:a dca -b:a 768k -ac 6 -ar 48000 -af loudnorm dune_part_two_tr_768k.dts',
                'estimated_size' => '~680 MB',
                'progress' => 74,
                'status' => 'processing',
                'output_file' => 'dune_part_two_tr_768k.dts',
            ]);
        }

        // 7. VIP Plans
        VipPlan::updateOrCreate(
            ['slug' => 'standart-uye'],
            [
                'name' => 'Standart Üye',
                'badge' => null,
                'monthly_price' => 0,
                'yearly_price' => 0,
                'description' => 'Temel Türkçe ses arşivi için ücretsiz başlangıç paketi.',
                'features' => [
                    'Günlük 3 Türkçe ses indirme limiti',
                    'Standart hız (AC3 / AAC formatları)',
                    '15 saniye indirme bekleme süresi',
                    'Tekil bölüm indirme desteği',
                    'Topluluk forum desteği',
                ],
                'is_popular' => false,
                'sort_order' => 1,
            ]
        );

        VipPlan::updateOrCreate(
            ['slug' => 'vip-pro'],
            [
                'name' => 'VIP Pro',
                'badge' => 'EN POPÜLER',
                'monthly_price' => 89,
                'yearly_price' => 67,
                'description' => 'Film ve dizi arşivcileri için tam kapsamlı yüksek hızlı VIP paket.',
                'features' => [
                    'Sınırsız yüksek hızlı CDN indirme',
                    'Tüm formatlar: EAC3 5.1, DTS-HD, FLAC',
                    'Sınırsız FFmpeg Format Dönüştürücü',
                    'Reklamsız anında tek tıkla indirme',
                    'Dizi sezonlarını toplu ZIP indirme',
                ],
                'is_popular' => true,
                'sort_order' => 2,
            ]
        );

        VipPlan::updateOrCreate(
            ['slug' => 'vip-studyo'],
            [
                'name' => 'VIP Stüdyo',
                'badge' => 'PROFESYONEL',
                'monthly_price' => 149,
                'yearly_price' => 112,
                'description' => 'Öncelikli dublaj talepleri ve çoklu cihaz erişimi isteyenler için.',
                'features' => [
                    "VIP Pro'daki tüm özellikler dahil",
                    'Aylık 5 özel dublaj / ses isteği hakkı',
                    '3 eşzamanlı cihaz & IP desteği',
                    'Özel Remux kayıpsız arşiv sunucusu',
                    '7/24 öncelikli senkron & FPS desteği',
                ],
                'is_popular' => false,
                'sort_order' => 3,
            ]
        );

        // 8. Sample Support Requests
        if (SupportRequest::count() === 0) {
            SupportRequest::create([
                'user_id' => $yuki->id,
                'type' => 'audio_request',
                'title' => 'Nosferatu (2024) — Türkçe Dublaj Ses Paketi',
                'description' => 'BluRay 23.976 FPS sürümü için stüdyo kaydı Türkçe EAC3 5.1 ses dosyası eklenebilir mi?',
                'fps_info' => '23.976 FPS',
                'status' => 'in_progress',
            ]);
            SupportRequest::create([
                'user_id' => $yuki->id,
                'type' => 'sync_issue',
                'title' => 'Blade Runner 2049 — 4K Remux Senkron Kayması',
                'description' => '01:12:40 sonrasında +450 ms gecikme oluşuyor, kontrol edebilir misiniz?',
                'fps_info' => '23.976 FPS',
                'timecode' => '01:12:40 (+450 ms)',
                'status' => 'pending',
            ]);
        }
    }
}
