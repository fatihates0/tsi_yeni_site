<?php

return [
    /*
    |--------------------------------------------------------------------------
    | RBAC Permission Catalog
    |--------------------------------------------------------------------------
    |
    | Central catalog of all admin permissions grouped by module.
    | Run `php artisan rbac:sync` after adding or updating entries.
    |
    */
    'modules' => [
        'dashboard' => [
            'label' => 'Genel Bakış',
            'permissions' => [
                'dashboard.view' => [
                    'page' => 'dashboard',
                    'action' => 'view',
                    'label' => 'Paneli Görüntüle',
                    'description' => 'Yönetim paneli özet istatistiklerini ve sistem durumunu görüntüler.',
                    'is_sensitive' => false,
                ],
            ],
        ],
        'media' => [
            'label' => 'İçerikler & Medya',
            'permissions' => [
                'media.view' => [
                    'page' => 'media',
                    'action' => 'view',
                    'label' => 'İçerikleri Görüntüle',
                    'description' => 'Film ve dizi içerik listesini görüntüler.',
                    'is_sensitive' => false,
                ],
                'media.create' => [
                    'page' => 'media',
                    'action' => 'create',
                    'label' => 'İçerik Oluştur',
                    'description' => 'Yeni film veya dizi içeriği ekler.',
                    'is_sensitive' => false,
                ],
                'media.edit' => [
                    'page' => 'media',
                    'action' => 'edit',
                    'label' => 'İçerik Düzenle',
                    'description' => 'Mevcut içerik bilgilerini günceller.',
                    'is_sensitive' => false,
                ],
                'media.delete' => [
                    'page' => 'media',
                    'action' => 'delete',
                    'label' => 'İçerik Sil',
                    'description' => 'İçerikleri ve bağlı kayıtları kalıcı olarak siler.',
                    'is_sensitive' => true,
                ],
                'media.bump' => [
                    'page' => 'media',
                    'action' => 'bump',
                    'label' => 'İçerik Öne Çıkar',
                    'description' => 'İçeriği ana sayfada en üst sıraya taşır.',
                    'is_sensitive' => false,
                ],
                'media.scan_disk' => [
                    'page' => 'media',
                    'action' => 'scan_disk',
                    'label' => 'Disk Tara',
                    'description' => 'Depolama sunucularındaki medya dosyalarını tarar.',
                    'is_sensitive' => false,
                ],
                'media.tracks.manage' => [
                    'page' => 'media',
                    'action' => 'tracks_manage',
                    'label' => 'Ses İzlerini Yönet',
                    'description' => 'İçeriklere ses izi ekler, düzenler veya siler.',
                    'is_sensitive' => false,
                ],
                'media.subtitles.manage' => [
                    'page' => 'media',
                    'action' => 'subtitles_manage',
                    'label' => 'Altyazıları Yönet',
                    'description' => 'İçeriklere altyazı dosyası ekler, düzenler veya siler.',
                    'is_sensitive' => false,
                ],
                'media.archives.view' => [
                    'page' => 'media',
                    'action' => 'archives_view',
                    'label' => 'Sezon Arşivlerini Görüntüle',
                    'description' => 'Sezon ZIP arşivlerini listeler.',
                    'is_sensitive' => false,
                ],
                'media.archives.manage' => [
                    'page' => 'media',
                    'action' => 'archives_manage',
                    'label' => 'Sezon Arşivlerini Yönet',
                    'description' => 'Sezon ZIP arşivlerini oluşturur veya siler.',
                    'is_sensitive' => false,
                ],
                'media.imdb.sync' => [
                    'page' => 'media',
                    'action' => 'imdb_sync',
                    'label' => 'IMDb Senkronizasyonu',
                    'description' => 'IMDb üzerinden meta veri ve afiş çeker.',
                    'is_sensitive' => false,
                ],
            ],
        ],
        'coming_soon' => [
            'label' => 'Yakında',
            'permissions' => [
                'coming_soon.view' => [
                    'page' => 'coming_soon',
                    'action' => 'view',
                    'label' => 'Yakında Listesini Görüntüle',
                    'description' => 'Yakında gelecek içerikleri görüntüler.',
                    'is_sensitive' => false,
                ],
                'coming_soon.manage' => [
                    'page' => 'coming_soon',
                    'action' => 'manage',
                    'label' => 'Yakında İçeriklerini Yönet',
                    'description' => 'Yakında listesine içerik ekler, düzenler veya siler.',
                    'is_sensitive' => false,
                ],
            ],
        ],
        'sources' => [
            'label' => 'Ses Tanımları',
            'permissions' => [
                'sources.view' => [
                    'page' => 'sources',
                    'action' => 'view',
                    'label' => 'Ses Tanımlarını Görüntüle',
                    'description' => 'Ses kaynakları, FPS profilleri, sürümler ve kodekleri görüntüler.',
                    'is_sensitive' => false,
                ],
                'sources.create' => [
                    'page' => 'sources',
                    'action' => 'create',
                    'label' => 'Ses Tanımı Oluştur',
                    'description' => 'Yeni ses kaynağı, FPS, sürüm veya kodek tanımı ekler.',
                    'is_sensitive' => false,
                ],
                'sources.edit' => [
                    'page' => 'sources',
                    'action' => 'edit',
                    'label' => 'Ses Tanımı Düzenle',
                    'description' => 'Mevcut ses tanımlarını günceller.',
                    'is_sensitive' => false,
                ],
                'sources.delete' => [
                    'page' => 'sources',
                    'action' => 'delete',
                    'label' => 'Ses Tanımı Sil',
                    'description' => 'Ses tanımlarını sistemden siler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'jobs' => [
            'label' => 'FFmpeg İşleri & Denetim',
            'permissions' => [
                'jobs.view' => [
                    'page' => 'jobs',
                    'action' => 'view',
                    'label' => 'Dönüştürme İşlerini Görüntüle',
                    'description' => 'Aktif ve geçmiş FFmpeg dönüştürme işlerini izler.',
                    'is_sensitive' => false,
                ],
                'jobs.retry' => [
                    'page' => 'jobs',
                    'action' => 'retry',
                    'label' => 'İşi Yeniden Başlat',
                    'description' => 'Başarısız veya durmuş dönüştürme işlerini yeniden kuyruğa alır.',
                    'is_sensitive' => false,
                ],
                'jobs.stop' => [
                    'page' => 'jobs',
                    'action' => 'stop',
                    'label' => 'İşi Durdur',
                    'description' => 'Çalışmakta olan FFmpeg işini durdurur.',
                    'is_sensitive' => false,
                ],
                'jobs.delete' => [
                    'page' => 'jobs',
                    'action' => 'delete',
                    'label' => 'İş Kaydını Sil',
                    'description' => 'Dönüştürme iş kayıtlarını temizler.',
                    'is_sensitive' => false,
                ],
                'jobs.storage_audit' => [
                    'page' => 'jobs',
                    'action' => 'storage_audit',
                    'label' => 'Depolama Denetimi Çalıştır',
                    'description' => 'Depolama alanındaki yetim dosyaları ve tutarsızlıkları denetler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'support' => [
            'label' => 'Destek Merkezi',
            'permissions' => [
                'support.view' => [
                    'page' => 'support',
                    'action' => 'view',
                    'label' => 'Destek Taleplerini Görüntüle',
                    'description' => 'Kullanıcı destek taleplerini ve mesajlarını görüntüler.',
                    'is_sensitive' => false,
                ],
                'support.reply' => [
                    'page' => 'support',
                    'action' => 'reply',
                    'label' => 'Destek Talebine Yanıt Ver',
                    'description' => 'Kullanıcıların destek taleplerine yanıt gönderir.',
                    'is_sensitive' => false,
                ],
                'support.edit' => [
                    'page' => 'support',
                    'action' => 'edit',
                    'label' => 'Destek Talebi Durumunu Düzenle',
                    'description' => 'Destek taleplerini kapatır veya durumunu değiştirir.',
                    'is_sensitive' => false,
                ],
                'support.delete' => [
                    'page' => 'support',
                    'action' => 'delete',
                    'label' => 'Destek Talebi Sil',
                    'description' => 'Destek taleplerini kalıcı olarak siler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'audio_requests' => [
            'label' => 'Ses İstekleri',
            'permissions' => [
                'audio_requests.view' => [
                    'page' => 'audio_requests',
                    'action' => 'view',
                    'label' => 'Ses İsteklerini Görüntüle',
                    'description' => 'Kullanıcıların oluşturduğu ses ve içerik isteklerini listeler.',
                    'is_sensitive' => false,
                ],
                'audio_requests.edit' => [
                    'page' => 'audio_requests',
                    'action' => 'edit',
                    'label' => 'Ses İsteklerini Düzenle',
                    'description' => 'İstek durumlarını ve yönetici notlarını günceller.',
                    'is_sensitive' => false,
                ],
                'audio_requests.approve' => [
                    'page' => 'audio_requests',
                    'action' => 'approve',
                    'label' => 'Ses İsteklerini Onayla / Tamamla',
                    'description' => 'İstekleri tamamlandı olarak işaretler veya toplu durum günceller.',
                    'is_sensitive' => false,
                ],
                'audio_requests.delete' => [
                    'page' => 'audio_requests',
                    'action' => 'delete',
                    'label' => 'Ses İsteği Sil',
                    'description' => 'Ses isteklerini sistemden siler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'comments' => [
            'label' => 'Yorum Moderasyonu',
            'permissions' => [
                'comments.pin' => [
                    'page' => 'comments',
                    'action' => 'pin',
                    'label' => 'Yorum Sabitle / Kaldır',
                    'description' => 'İçerik altındaki yorumları başa sabitler.',
                    'is_sensitive' => false,
                ],
                'comments.delete' => [
                    'page' => 'comments',
                    'action' => 'delete',
                    'label' => 'Yorum Sil',
                    'description' => 'Uygunsuz kullanıcı yorumlarını siler.',
                    'is_sensitive' => false,
                ],
            ],
        ],
        'vip' => [
            'label' => 'VIP Sistemi',
            'permissions' => [
                'vip.view' => [
                    'page' => 'vip',
                    'action' => 'view',
                    'label' => 'VIP Sistemini Görüntüle',
                    'description' => 'VIP planlarını ve üye abonelik durumlarını görüntüler.',
                    'is_sensitive' => false,
                ],
                'vip.plans.manage' => [
                    'page' => 'vip',
                    'action' => 'plans_manage',
                    'label' => 'VIP Planlarını Yönet',
                    'description' => 'VIP paketlerini oluşturur, düzenler veya siler.',
                    'is_sensitive' => true,
                ],
                'vip.users.assign' => [
                    'page' => 'vip',
                    'action' => 'users_assign',
                    'label' => 'Kullanıcıya VIP Tanımla',
                    'description' => 'Kullanıcılara manuel VIP üyelik veya süre tanımlar.',
                    'is_sensitive' => true,
                ],
                'vip.users.overrides' => [
                    'page' => 'vip',
                    'action' => 'users_overrides',
                    'label' => 'VIP Limit İstisnaları',
                    'description' => 'Kullanıcı bazlı özel indirme/dönüştürme limitleri belirler.',
                    'is_sensitive' => true,
                ],
                'vip.installments.manage' => [
                    'page' => 'vip',
                    'action' => 'installments_manage',
                    'label' => 'VIP Taksitlerini Yönet',
                    'description' => 'Taksitli VIP ödemelerini onaylar veya düzenler.',
                    'is_sensitive' => true,
                ],
                'vip.logs.view' => [
                    'page' => 'vip',
                    'action' => 'logs_view',
                    'label' => 'VIP Erişim Kayıtlarını Görüntüle',
                    'description' => 'VIP geçmişi ve erişim loglarını inceler.',
                    'is_sensitive' => false,
                ],
            ],
        ],
        'users' => [
            'label' => 'Üye Yönetimi',
            'permissions' => [
                'users.view' => [
                    'page' => 'users',
                    'action' => 'view',
                    'label' => 'Üyeleri Görüntüle',
                    'description' => 'Kayıtlı kullanıcı listesini ve detaylarını görüntüler.',
                    'is_sensitive' => false,
                ],
                'users.edit' => [
                    'page' => 'users',
                    'action' => 'edit',
                    'label' => 'Üye Bilgilerini Düzenle',
                    'description' => 'Üye hesap bilgilerini ve ayarlarını günceller.',
                    'is_sensitive' => true,
                ],
                'users.ban' => [
                    'page' => 'users',
                    'action' => 'ban',
                    'label' => 'Üye Yasakla / Yasağı Kaldır',
                    'description' => 'Kullanıcı hesaplarını geçici veya süresiz yasaklar.',
                    'is_sensitive' => true,
                ],
                'users.delete' => [
                    'page' => 'users',
                    'action' => 'delete',
                    'label' => 'Üye Sil',
                    'description' => 'Kullanıcı hesabını kalıcı olarak siler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'gateways' => [
            'label' => 'Gateway Sunucuları & Trafik',
            'permissions' => [
                'gateways.view' => [
                    'page' => 'gateways',
                    'action' => 'view',
                    'label' => 'Gateway Sunucularını Görüntüle',
                    'description' => 'Go Gateway sunucularını, metriklerini ve uyarılarını görüntüler.',
                    'is_sensitive' => false,
                ],
                'gateways.manage' => [
                    'page' => 'gateways',
                    'action' => 'manage',
                    'label' => 'Gateway Sunucularını Yönet',
                    'description' => 'Gateway sunucusu ekler, düzenler, anahtar yeniler, kayıt tokeni üretir veya replikasyon başlatır.',
                    'is_sensitive' => true,
                ],
                'gateways.test' => [
                    'page' => 'gateways',
                    'action' => 'test',
                    'label' => 'Gateway Bağlantısını Test Et',
                    'description' => 'Gateway sunucularına canlı durum ve HMAC bağlantı testi yapar.',
                    'is_sensitive' => false,
                ],
                'gateways.traffic.view' => [
                    'page' => 'traffic',
                    'action' => 'traffic_view',
                    'label' => 'Trafik & Aktif İndirmeleri Görüntüle',
                    'description' => 'Canlı indirme oturumlarını ve günlük/haftalık/aylık trafik istatistiklerini görüntüler.',
                    'is_sensitive' => false,
                ],
                'gateways.traffic.manage' => [
                    'page' => 'traffic',
                    'action' => 'traffic_manage',
                    'label' => 'Trafik & İndirmeleri Yönet',
                    'description' => 'Aktif indirmeleri sonlandırır, kullanıcı indirmelerini iptal eder ve özel hız limiti tanımlar.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'settings' => [
            'label' => 'Sistem Ayarları',
            'permissions' => [
                'settings.view' => [
                    'page' => 'settings',
                    'action' => 'view',
                    'label' => 'Ayarları Görüntüle',
                    'description' => 'Site ve sistem yapılandırma ayarlarını görüntüler.',
                    'is_sensitive' => false,
                ],
                'settings.edit' => [
                    'page' => 'settings',
                    'action' => 'edit',
                    'label' => 'Ayarları Düzenle',
                    'description' => 'Site genel ayarlarını ve limitleri değiştirir.',
                    'is_sensitive' => true,
                ],
                'settings.system_tools' => [
                    'page' => 'settings',
                    'action' => 'system_tools',
                    'label' => 'Sistem Araçlarını Kullan',
                    'description' => 'FFprobe kurulumu, veri dışa/içe aktarma araçlarını çalıştırır.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'rbac' => [
            'label' => 'Yetki & Rol Yönetimi',
            'permissions' => [
                'rbac.admins.view' => [
                    'page' => 'admins',
                    'action' => 'view',
                    'label' => 'Yöneticileri Görüntüle',
                    'description' => 'Yönetici hesaplarını ve yetki düzeylerini görüntüler.',
                    'is_sensitive' => true,
                ],
                'rbac.admins.create' => [
                    'page' => 'admins',
                    'action' => 'create',
                    'label' => 'Yönetici Oluştur / Ata',
                    'description' => 'Yeni yönetici oluşturur veya mevcut üyeyi yönetici yapar.',
                    'is_sensitive' => true,
                ],
                'rbac.admins.edit' => [
                    'page' => 'admins',
                    'action' => 'edit',
                    'label' => 'Yönetici Yetkilerini Düzenle',
                    'description' => 'Yöneticilerin rollerini, hiyerarşisini ve özel izinlerini düzenler.',
                    'is_sensitive' => true,
                ],
                'rbac.admins.suspend' => [
                    'page' => 'admins',
                    'action' => 'suspend',
                    'label' => 'Yönetici Askıya Al / Aktifleştir',
                    'description' => 'Yönetici hesabının yönetim paneli erişimini askıya alır.',
                    'is_sensitive' => true,
                ],
                'rbac.admins.delete' => [
                    'page' => 'admins',
                    'action' => 'delete',
                    'label' => 'Yönetici Yetkisini Kaldır',
                    'description' => 'Yöneticiyi standart üyeye düşürür veya hesabını siler.',
                    'is_sensitive' => true,
                ],
                'rbac.roles.view' => [
                    'page' => 'roles',
                    'action' => 'view',
                    'label' => 'Rolleri Görüntüle',
                    'description' => 'Sistem rollerini ve izin matrisini görüntüler.',
                    'is_sensitive' => true,
                ],
                'rbac.roles.create' => [
                    'page' => 'roles',
                    'action' => 'create',
                    'label' => 'Rol Oluştur',
                    'description' => 'Yeni yönetici rolü tanımlar.',
                    'is_sensitive' => true,
                ],
                'rbac.roles.edit' => [
                    'page' => 'roles',
                    'action' => 'edit',
                    'label' => 'Rol Düzenle',
                    'description' => 'Mevcut rollerin izinlerini ve hiyerarşi seviyesini günceller.',
                    'is_sensitive' => true,
                ],
                'rbac.roles.delete' => [
                    'page' => 'roles',
                    'action' => 'delete',
                    'label' => 'Rol Sil',
                    'description' => 'Sistem dışı rolleri kalıcı olarak siler.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'audit_logs' => [
            'label' => 'Denetim Kayıtları',
            'permissions' => [
                'audit_logs.view' => [
                    'page' => 'audit_logs',
                    'action' => 'view',
                    'label' => 'Denetim Kayıtlarını Görüntüle',
                    'description' => 'Yönetici işlem geçmişini ve değişiklik farklarını inceler.',
                    'is_sensitive' => true,
                ],
                'audit_logs.export' => [
                    'page' => 'audit_logs',
                    'action' => 'export',
                    'label' => 'Denetim Kayıtlarını Dışa Aktar',
                    'description' => 'Denetim kayıtlarını dosya olarak dışa aktarır.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'invitations' => [
            'label' => 'Davetiye Sistemi',
            'permissions' => [
                'invitations.view' => [
                    'page' => 'invitations',
                    'action' => 'view',
                    'label' => 'Davetiyeleri Görüntüle',
                    'description' => 'Davetiye listesini, ayrıntılarını ve raporları görüntüler.',
                    'is_sensitive' => false,
                ],
                'invitations.create' => [
                    'page' => 'invitations',
                    'action' => 'create',
                    'label' => 'Yönetici Davetiyesi Oluştur',
                    'description' => 'Sistem/yönetici kaynaklı tek veya çok kullanımlı özel davetiye oluşturur.',
                    'is_sensitive' => false,
                ],
                'invitations.revoke' => [
                    'page' => 'invitations',
                    'action' => 'revoke',
                    'label' => 'Davetiye İptal & Engelleme',
                    'description' => 'Aktif davetiyeleri iptal eder veya güvenlik nedeniyle engeller.',
                    'is_sensitive' => true,
                ],
                'invitations.balance.manage' => [
                    'page' => 'invitations',
                    'action' => 'balance_manage',
                    'label' => 'Bakiye & Kullanıcı Engeli Yönet',
                    'description' => 'Kullanıcı bazında davetiye hakkı ekler, azaltır, sıfırlar veya üretim yetkisini engeller.',
                    'is_sensitive' => true,
                ],
                'invitations.bulk.manage' => [
                    'page' => 'invitations',
                    'action' => 'bulk_manage',
                    'label' => 'Toplu Hak İşlemleri',
                    'description' => 'Kullanıcı gruplarına veya VIP paketlerine toplu davetiye hakkı dağıtır.',
                    'is_sensitive' => true,
                ],
                'invitations.tree.view' => [
                    'page' => 'invitations',
                    'action' => 'tree_view',
                    'label' => 'Davet İlişkileri & Ağaç Görünümü',
                    'description' => 'Üye davet zincirini ve hiyerarşik ağaç görünümünü inceler.',
                    'is_sensitive' => false,
                ],
                'invitations.settings.manage' => [
                    'page' => 'invitations',
                    'action' => 'settings_manage',
                    'label' => 'Davetiye Ayarları & VIP Kuralları',
                    'description' => 'Kayıt modunu, geçerlilik/iade politikalarını ve VIP/grup kurallarını yönetir.',
                    'is_sensitive' => true,
                ],
                'invitations.logs.view' => [
                    'page' => 'invitations',
                    'action' => 'logs_view',
                    'label' => 'Davetiye Denetim Kayıtları',
                    'description' => 'Davetiye bakiye hareketlerini ve denetim kayıtlarını inceler.',
                    'is_sensitive' => false,
                ],
                'invitations.export' => [
                    'page' => 'invitations',
                    'action' => 'export',
                    'label' => 'Davetiye Raporlarını Dışa Aktar',
                    'description' => 'Davetiye ve dönüşüm raporlarını CSV olarak dışa aktarır.',
                    'is_sensitive' => true,
                ],
            ],
        ],
        'mail' => [
            'label' => 'Toplu Mail',
            'permissions' => [
                'mail.view' => [
                    'page' => 'bulk_mail',
                    'action' => 'view',
                    'label' => 'Mail Kuyruğu & Geçmişi Görüntüle',
                    'description' => 'Toplu mail gönderim kuyruğunu, kampanyaları ve gönderim geçmişini görüntüler.',
                    'is_sensitive' => false,
                ],
                'mail.send' => [
                    'page' => 'bulk_mail',
                    'action' => 'send',
                    'label' => 'Toplu Mail Gönder & Yönet',
                    'description' => 'Üyelere veya üye gruplarına toplu e-posta gönderir, kampanyaları iptal eder veya yeniden dener.',
                    'is_sensitive' => true,
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Roles
    |--------------------------------------------------------------------------
    |
    | Seeded/synced idempotently by `php artisan rbac:sync`.
    | System roles (`is_system => true`) cannot be deleted or have slug changed.
    |
    */
    'roles' => [
        [
            'slug' => 'super-admin',
            'name' => 'Süper Yönetici',
            'description' => 'Tüm sistem yetkilerine sahip en üst düzey yönetici rolü.',
            'hierarchy_level' => 100,
            'is_system' => true,
            'color' => '#f5c518',
            'permissions' => ['*'],
        ],
        [
            'slug' => 'content-editor',
            'name' => 'İçerik Editörü',
            'description' => 'İçerikler, ses tanımları, FFmpeg işleri ve ses isteklerini yönetir.',
            'hierarchy_level' => 50,
            'is_system' => false,
            'color' => '#34d399',
            'permissions' => [
                'dashboard.view',
                'media.view',
                'media.create',
                'media.edit',
                'media.bump',
                'media.scan_disk',
                'media.tracks.manage',
                'media.subtitles.manage',
                'media.archives.view',
                'media.archives.manage',
                'media.imdb.sync',
                'coming_soon.view',
                'coming_soon.manage',
                'sources.view',
                'sources.create',
                'sources.edit',
                'jobs.view',
                'jobs.retry',
                'audio_requests.view',
                'audio_requests.edit',
                'audio_requests.approve',
            ],
        ],
        [
            'slug' => 'moderator',
            'name' => 'Moderatör',
            'description' => 'Destek talepleri, yorum moderasyonu ve ses isteklerini yönetir.',
            'hierarchy_level' => 30,
            'is_system' => false,
            'color' => '#38bdf8',
            'permissions' => [
                'dashboard.view',
                'media.view',
                'coming_soon.view',
                'support.view',
                'support.reply',
                'support.edit',
                'audio_requests.view',
                'comments.pin',
                'comments.delete',
                'users.view',
            ],
        ],
    ],
];
