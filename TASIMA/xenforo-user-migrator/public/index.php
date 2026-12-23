<?php

declare(strict_types=1);

$remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (! in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    echo 'Bu araç yalnızca localhost (127.0.0.1) üzerinden çalıştırılabilir.';
    exit;
}
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>XenForo → MySQL Kullanıcı Aktarım Aracı</title>
<style>
  :root {
    --bg: #0c0f14;
    --surface: #141923;
    --surface-2: #1b2230;
    --border: #283244;
    --text: #e8edf6;
    --muted: #93a1b8;
    --accent: #3b82f6;
    --accent-hover: #2563eb;
    --ok: #22c55e;
    --warn: #f59e0b;
    --err: #ef4444;
    --radius: 10px;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    background: var(--bg);
    color: var(--text);
    line-height: 1.45;
  }
  .container { max-width: 1180px; margin: 0 auto; padding: 24px 20px 64px; }
  header {
    display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center;
    gap: 12px; margin-bottom: 20px; border-bottom: 1px solid var(--border); padding-bottom: 16px;
  }
  h1 { margin: 0; font-size: 20px; font-weight: 650; }
  .subtitle { color: var(--muted); font-size: 13px; margin-top: 2px; }
  .badge {
    display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px;
    border-radius: 999px; font-size: 12px; font-weight: 600; border: 1px solid var(--border);
    background: var(--surface-2); color: var(--text);
  }
  .badge.ok { border-color: rgba(34,197,94,.4); color: #86efac; background: rgba(34,197,94,.12); }
  .badge.warn { border-color: rgba(245,158,11,.4); color: #fcd34d; background: rgba(245,158,11,.12); }
  .badge.err { border-color: rgba(239,68,68,.4); color: #fca5a5; background: rgba(239,68,68,.12); }
  .badge.info { border-color: rgba(59,130,246,.4); color: #93c5fd; background: rgba(59,130,246,.12); }

  .steps { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 22px; }
  .step-pill {
    padding: 10px 12px; border-radius: var(--radius); border: 1px solid var(--border);
    background: var(--surface); color: var(--muted); font-size: 13px; cursor: pointer;
    display: flex; align-items: center; gap: 8px; transition: border-color .15s, color .15s;
  }
  .step-pill.active { border-color: var(--accent); color: var(--text); background: rgba(59,130,246,.1); }
  .step-pill.done { border-color: rgba(34,197,94,.45); color: #bbf7d0; }
  .step-num {
    width: 22px; height: 22px; border-radius: 999px; background: var(--surface-2);
    display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px;
  }
  .step-pill.active .step-num { background: var(--accent); color: #fff; }
  .step-pill.done .step-num { background: var(--ok); color: #052e16; }

  .card {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); padding: 20px; margin-bottom: 16px;
  }
  .card h2 { margin: 0 0 12px; font-size: 16px; }
  .card h3 { margin: 0 0 10px; font-size: 14px; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; }
  .grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16px; }
  .grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
  .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 16px; }
  .stat {
    background: var(--surface-2); border: 1px solid var(--border); border-radius: 8px;
    padding: 12px 14px;
  }
  .stat .label { color: var(--muted); font-size: 12px; }
  .stat .value { font-size: 24px; font-weight: 700; margin-top: 2px; }

  label { display: block; font-size: 13px; color: var(--muted); margin-bottom: 5px; }
  input[type="text"], input[type="password"], input[type="number"], input[type="url"], select {
    width: 100%; padding: 9px 11px; border-radius: 8px; border: 1px solid var(--border);
    background: var(--surface-2); color: var(--text); font-size: 14px; outline: none;
  }
  input:focus, select:focus { border-color: var(--accent); }
  .field { margin-bottom: 12px; }
  .checkbox-row { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--text); cursor: pointer; }
  .checkbox-row input { width: auto; accent-color: var(--accent); }

  .btn-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 14px; }
  button, .btn-link {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    padding: 9px 16px; border-radius: 8px; border: 1px solid transparent;
    font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none;
    transition: background .15s, opacity .15s;
  }
  button:disabled { opacity: .45; cursor: not-allowed; }
  .btn-primary { background: var(--accent); color: #fff; }
  .btn-primary:hover:not(:disabled) { background: var(--accent-hover); }
  .btn-secondary { background: var(--surface-2); color: var(--text); border-color: var(--border); }
  .btn-secondary:hover:not(:disabled) { background: #242d3f; }
  .btn-danger { background: var(--err); color: #fff; }
  .btn-danger:hover:not(:disabled) { background: #dc2626; }
  .btn-ok { background: var(--ok); color: #052e16; }

  .alert {
    padding: 12px 14px; border-radius: 8px; font-size: 13px; margin: 12px 0;
    border: 1px solid var(--border); background: var(--surface-2);
  }
  .alert.ok { border-color: rgba(34,197,94,.45); background: rgba(34,197,94,.1); color: #bbf7d0; }
  .alert.warn { border-color: rgba(245,158,11,.45); background: rgba(245,158,11,.1); color: #fde68a; }
  .alert.err { border-color: rgba(239,68,68,.45); background: rgba(239,68,68,.1); color: #fecaca; }
  .alert ul { margin: 6px 0 0 18px; padding: 0; }

  .progress-wrap {
    width: 100%; height: 12px; background: var(--surface-2);
    border-radius: 999px; overflow: hidden; border: 1px solid var(--border); margin: 10px 0;
  }
  .progress-bar { height: 100%; background: var(--accent); width: 0%; transition: width .2s; }

  .table-wrap { overflow-x: auto; border: 1px solid var(--border); border-radius: 8px; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { padding: 9px 10px; border-bottom: 1px solid var(--border); text-align: left; vertical-align: middle; }
  th { background: var(--surface-2); color: var(--muted); font-weight: 600; position: sticky; top: 0; }
  tr:last-child td { border-bottom: none; }
  tr:hover td { background: rgba(255,255,255,.02); }
  .scroll-box { max-height: 440px; overflow-y: auto; }

  .chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
  .toolbar { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 12px; align-items: center; }
  .toolbar input { max-width: 280px; }
  .toolbar select { max-width: 220px; }

  .hidden { display: none !important; }
  .muted { color: var(--muted); font-size: 12px; }
  .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
  .gate-box {
    border: 1px solid rgba(245,158,11,.5); background: rgba(245,158,11,.06);
    border-radius: 10px; padding: 18px; margin-top: 14px;
  }
  .source-tabs {
    display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; margin-bottom: 14px;
  }
  .source-tab {
    padding: 9px 12px; border-radius: 8px; border: 1px solid var(--border);
    background: var(--surface-2); color: var(--muted); font-size: 13px; font-weight: 600;
    cursor: pointer; text-align: center;
  }
  .source-tab.active {
    border-color: var(--accent); background: rgba(59,130,246,.14); color: var(--text);
  }
  @media (max-width: 820px) {
    .grid-2, .grid-3, .steps { grid-template-columns: 1fr; }
  }
</style>
</head>
<body>
<div class="container">
  <header>
    <div>
      <h1>XenForo → MySQL Kullanıcı Aktarım Aracı</h1>
      <div class="subtitle">Yalnızca yerel (127.0.0.1) çalışır • Ana projede kod değişikliği yapmaz • Onaysız hiçbir kayıt eklemez</div>
    </div>
    <div style="display:flex;gap:8px;align-items:center;">
      <span class="badge info">Salt-okunur test / Yalnızca INSERT</span>
      <button type="button" id="btnResetSession" class="btn-secondary" style="padding:6px 11px;font-size:12px;">Oturumu Temizle</button>
    </div>
  </header>

  <nav class="steps" id="stepNav">
    <div class="step-pill active" data-step="1"><span class="step-num">1</span> Bağlantı & Doğrulama</div>
    <div class="step-pill" data-step="2"><span class="step-num">2</span> Çekme & Grup Eşleştirme</div>
    <div class="step-pill" data-step="3"><span class="step-num">3</span> Dry-Run Önizleme</div>
    <div class="step-pill" data-step="4"><span class="step-num">4</span> Onay & Aktarım</div>
  </nav>

  <div id="globalAlert" class="alert hidden"></div>

  <!-- STEP 1 -->
  <section id="step1" class="step-panel">
    <div class="grid-2">
      <div class="card">
        <h3>XenForo Kaynak Seçimi</h3>
        <div class="source-tabs" id="sourceTabs">
          <button type="button" class="source-tab active" data-source="mysql">XenForo MySQL (Önerilen)</button>
          <button type="button" class="source-tab" data-source="api">XenForo REST API</button>
        </div>

        <div id="sourceMysqlPane">
          <div class="grid-2">
            <div class="field">
              <label for="xfDbHost">Host</label>
              <input type="text" id="xfDbHost" value="127.0.0.1">
            </div>
            <div class="field">
              <label for="xfDbPort">Port</label>
              <input type="number" id="xfDbPort" value="3306" min="1" max="65535">
            </div>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="xfDbName">XenForo Veritabanı Adı</label>
              <input type="text" id="xfDbName" placeholder="xenforo_temp">
            </div>
            <div class="field">
              <label for="xfDbPrefix">Tablo Öneki</label>
              <input type="text" id="xfDbPrefix" value="xf_">
            </div>
          </div>
          <div class="grid-2">
            <div class="field">
              <label for="xfDbUser">Kullanıcı Adı</label>
              <input type="text" id="xfDbUser" value="root">
            </div>
            <div class="field">
              <label for="xfDbPass">Şifre</label>
              <input type="password" id="xfDbPass" placeholder="(Boş olabilir)">
            </div>
          </div>
          <p class="muted" style="margin:6px 0 0;">
            <strong>Avantajlar:</strong> Mevcut <code>$2y$</code> bcrypt şifreler aynen taşınır, gerçek grup adları (<code>xf_user_group</code>) ve abonelik bitişleri (<code>xf_user_upgrade_active</code>) okunur.
            Uzak 3306 portu kapalıysa sadece <code>xf_user</code>, <code>xf_user_authenticate</code>, <code>xf_user_group</code> ve <code>xf_user_upgrade_active</code> tablolarının yedeğini yerel geçici bir DB'ye aktarıp buradan bağlanabilirsiniz.
          </p>
        </div>

        <div id="sourceApiPane" class="hidden">
          <div class="field">
            <label for="xfBaseUrl">Forum URL (örn. https://forum.siteadi.com)</label>
            <input type="url" id="xfBaseUrl" placeholder="https://forum.siteadi.com">
          </div>
          <div class="field">
            <label for="xfApiKey">Super User API Key (XF-Api-Key)</label>
            <input type="password" id="xfApiKey" placeholder="XenForo Admin → Kurulum → API anahtarları">
          </div>
          <div class="field">
            <label for="xfApiUserId">Yönetici User ID (XF-Api-User)</label>
            <input type="number" id="xfApiUserId" value="1" min="1">
          </div>
          <label class="checkbox-row">
            <input type="checkbox" id="xfSslVerify" checked>
            SSL sertifikasını doğrula (önerilen)
          </label>
          <p class="muted" style="margin:10px 0 0;">
            Not: XenForo REST API şifre hash'i dönmez. Aktarılan üyeler ilk girişte "Şifremi Unuttum" kullanmalıdır.
            <code>email</code>, <code>user_state</code>, <code>is_banned</code> ve grup ID'leri için <strong>Super User Key</strong> + <code>user:read</code> gerekir.
          </p>
        </div>
      </div>

      <div class="card">
        <h3>Hedef MySQL Veritabanı</h3>
        <div class="grid-2">
          <div class="field">
            <label for="dbHost">Host</label>
            <input type="text" id="dbHost" value="127.0.0.1">
          </div>
          <div class="field">
            <label for="dbPort">Port</label>
            <input type="number" id="dbPort" value="3306" min="1" max="65535">
          </div>
        </div>
        <div class="field">
          <label for="dbName">Veritabanı Adı</label>
          <input type="text" id="dbName" placeholder="tsi_yeni_site">
        </div>
        <div class="grid-2">
          <div class="field">
            <label for="dbUser">Kullanıcı Adı</label>
            <input type="text" id="dbUser" value="root">
          </div>
          <div class="field">
            <label for="dbPass">Şifre</label>
            <input type="password" id="dbPass" placeholder="(Boş olabilir)">
          </div>
        </div>
        <p class="muted" style="margin:10px 0 0;">
          Bu bilgiler diske kaydedilmez; yalnızca geçici PHP oturum belleğinde tutulur.
          Hedef DB'de asla <code>UPDATE</code> veya <code>DELETE</code> çalıştırılmaz.
        </p>
      </div>
    </div>

    <div class="card">
      <div class="btn-row" style="margin-top:0;">
        <button type="button" id="btnTestConn" class="btn-primary">Bağlantıları Test Et (Salt-Okunur)</button>
        <button type="button" id="btnGoStep2" class="btn-secondary" disabled>Adım 2'ye Geç →</button>
      </div>
      <div id="connDiagnostics" class="hidden" style="margin-top:14px;"></div>
    </div>
  </section>

  <!-- STEP 2 -->
  <section id="step2" class="step-panel hidden">
    <div class="card">
      <h2>1. XenForo Kullanıcılarını Çek</h2>
      <p class="muted" id="fetchHelpText" style="margin:0 0 10px;">
        XenForo MySQL tabloları tek sorguda salt-okunur okunur. Bu adımda hedef DB'ye hiçbir şey yazılmaz.
      </p>
      <div class="btn-row" style="margin-top:0;">
        <button type="button" id="btnFetchUsers" class="btn-primary">Kullanıcıları ve Grupları Çek (Tek Sorgu)</button>
        <button type="button" id="btnCancelFetch" class="btn-secondary hidden">Durdur</button>
        <span id="fetchStatus" class="muted"></span>
      </div>
      <div class="progress-wrap">
        <div class="progress-bar" id="fetchProgressBar"></div>
      </div>
    </div>

    <div class="card hidden" id="groupMappingCard">
      <h2>2. Grup → VIP Planı Eşleştirme</h2>
      <p class="muted" style="margin:0 0 12px;">
        Banlı ve e-posta onaysız üyeler otomatik elenir. Çoklu gruba sahip kullanıcılarda <strong>Öncelik</strong> değeri yüksek olan kural (eşitse birincil grup) uygulanır.
        Eşleştirilmeyen gruplar otomatik olarak varsayılan <strong>Standart Üye</strong> planına atanır.
      </p>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Grup ID</th>
              <th>Grup Etiketi (Not)</th>
              <th>Üye Sayısı</th>
              <th>Örnek Kullanıcılar</th>
              <th>İşlem</th>
              <th>Hedef VIP Planı</th>
              <th>Süre</th>
              <th>Öncelik</th>
            </tr>
          </thead>
          <tbody id="groupMappingBody"></tbody>
        </table>
      </div>

      <div id="avatarOptionWrap" style="margin-top:14px;display:flex;flex-wrap:wrap;gap:18px;align-items:center;">
        <label class="checkbox-row">
          <input type="checkbox" id="optUseXfAvatar">
          XenForo avatar URL'lerini taşı (varsayılan kapalı — uygulamanın kendi avatarı atanır)
        </label>
      </div>

      <div class="btn-row">
        <button type="button" id="btnBuildPreview" class="btn-primary">Dry-Run Önizleme Oluştur →</button>
        <button type="button" class="btn-secondary" onclick="goStep(1)">← Adım 1</button>
      </div>
    </div>
  </section>

  <!-- STEP 3 -->
  <section id="step3" class="step-panel hidden">
    <div class="card">
      <h2>Dry-Run Önizleme (Veritabanına Yazılmadı)</h2>
      <div class="stats" id="previewStats"></div>
      <div class="chips" id="vipDistChips"></div>

      <div class="toolbar">
        <input type="text" id="previewSearch" placeholder="Kullanıcı adı veya e-posta ara...">
        <select id="previewFilter">
          <option value="all">Tümü</option>
          <option value="ready">Aktarılacak (Hazır)</option>
          <option value="banned">Banlı (Atlanacak)</option>
          <option value="unverified_email">E-posta Onaysız (Atlanacak)</option>
          <option value="duplicate_email_db">Çakışan E-posta (DB)</option>
          <option value="duplicate_name_db">Çakışan Kullanıcı Adı (DB)</option>
          <option value="duplicate_in_batch">Mükerrer (XenForo)</option>
          <option value="group_skipped">Grup Kuralı Atlanan</option>
          <option value="invalid">Geçersiz E-posta/Ad</option>
        </select>
        <span class="muted" id="previewVisibleCount"></span>
        <a class="btn-link btn-secondary" style="padding:6px 11px;font-size:12px;" href="api.php?action=download_report&scope=preview&format=csv">CSV İndir</a>
      </div>

      <div class="table-wrap scroll-box">
        <table>
          <thead>
            <tr>
              <th style="width:42px;">Seç</th>
              <th>Durum</th>
              <th>XF ID</th>
              <th>Kullanıcı Adı</th>
              <th>E-posta</th>
              <th>Gruplar</th>
              <th>Şifre</th>
              <th>VIP Planı / Sebep</th>
              <th>Bitiş</th>
            </tr>
          </thead>
          <tbody id="previewTableBody"></tbody>
        </table>
      </div>

      <div class="btn-row">
        <button type="button" id="btnGoStep4" class="btn-primary">Onay Adımına Geç →</button>
        <button type="button" class="btn-secondary" onclick="goStep(2)">← Grup Eşleştirmeyi Düzenle</button>
      </div>
    </div>
  </section>

  <!-- STEP 4 -->
  <section id="step4" class="step-panel hidden">
    <div class="card" id="confirmCard">
      <h2>Son Onay ve Transaction Aktarım</h2>
      <div id="confirmSummary" class="alert warn"></div>

      <div class="gate-box">
        <label class="checkbox-row" style="margin-bottom:12px;">
          <input type="checkbox" id="chkWriteVipHistory" checked>
          Standart dışı VIP atanan üyeler için <code>vip_subscriptions_history</code> tablosuna <code>assigned</code> kaydı yaz
        </label>
        <label class="checkbox-row" style="margin-bottom:14px;">
          <input type="checkbox" id="chkFinalConfirm">
          <strong>Önizleme özetini kontrol ettim; yukarıdaki yeni kullanıcıların hedef veritabanına INSERT ile eklenmesini onaylıyorum.</strong>
        </label>
        <div class="field" style="max-width:340px;">
          <label for="txtConfirmWord">Devam etmek için büyük harfle <code>ONAYLIYORUM</code> yazın:</label>
          <input type="text" id="txtConfirmWord" placeholder="ONAYLIYORUM" autocomplete="off">
        </div>
        <div class="btn-row">
          <button type="button" id="btnExecuteImport" class="btn-danger" disabled>Onayla ve Veritabanına Aktar</button>
          <button type="button" class="btn-secondary" onclick="goStep(3)">← Önizlemeye Dön</button>
        </div>
      </div>
    </div>

    <div class="card hidden" id="resultCard">
      <h2>Aktarım Tamamlandı</h2>
      <div class="stats" id="resultStats"></div>
      <div id="resultMessage" class="alert ok"></div>
      <div class="btn-row">
        <a class="btn-link btn-primary" href="api.php?action=download_report&scope=report&format=json">JSON Raporu İndir</a>
        <a class="btn-link btn-secondary" href="api.php?action=download_report&scope=report&format=csv">CSV Raporu İndir</a>
        <button type="button" id="btnNewSession" class="btn-secondary">Yeni Oturum / Bilgileri Temizle</button>
      </div>
    </div>
  </section>
</div>

<script>
const state = {
  csrfToken: '',
  currentStep: 1,
  sourceType: 'mysql',
  hasXfUpgrades: false,
  connectionsOk: false,
  vipPlans: [],
  defaultPlanId: null,
  discoveredGroups: [],
  fetchAborted: false,
  preview: null,
  excludedXfIds: new Set(),
};

function applySourceTypeUi(sourceType) {
  state.sourceType = sourceType === 'api' ? 'api' : 'mysql';
  document.querySelectorAll('.source-tab').forEach((tab) => {
    tab.classList.toggle('active', tab.dataset.source === state.sourceType);
  });
  document.getElementById('sourceMysqlPane').classList.toggle('hidden', state.sourceType !== 'mysql');
  document.getElementById('sourceApiPane').classList.toggle('hidden', state.sourceType !== 'api');

  const fetchBtn = document.getElementById('btnFetchUsers');
  const fetchHelp = document.getElementById('fetchHelpText');
  const avatarWrap = document.getElementById('avatarOptionWrap');
  if (state.sourceType === 'mysql') {
    fetchBtn.textContent = 'Kullanıcıları ve Grupları Çek (Tek Sorgu)';
    fetchHelp.innerHTML = 'XenForo MySQL tabloları (<code>xf_user</code>, <code>xf_user_authenticate</code>, <code>xf_user_group</code>) tek sorguda salt-okunur okunur. Bu adımda hedef DB\'ye hiçbir şey yazılmaz.';
    avatarWrap.classList.add('hidden');
  } else {
    fetchBtn.textContent = 'Kullanıcıları Çek';
    fetchHelp.innerHTML = 'Tüm sayfalar sırayla <code>GET /api/users?page=N&amp;api_bypass_permissions=1</code> üzerinden salt-okunur çekilir. Bu adımda hedef DB\'ye hiçbir şey yazılmaz.';
    avatarWrap.classList.remove('hidden');
  }
}

document.querySelectorAll('.source-tab').forEach((tab) => {
  tab.addEventListener('click', () => applySourceTypeUi(tab.dataset.source));
});

function esc(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

function showAlert(msg, kind = 'err') {
  const el = document.getElementById('globalAlert');
  el.className = 'alert ' + kind;
  el.textContent = msg;
  el.classList.remove('hidden');
}

function hideAlert() {
  document.getElementById('globalAlert').classList.add('hidden');
}

async function apiGet(action) {
  const res = await fetch('api.php?action=' + encodeURIComponent(action), { credentials: 'same-origin' });
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
  return data;
}

async function apiPost(action, body = {}) {
  const res = await fetch('api.php?action=' + encodeURIComponent(action), {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-Token': state.csrfToken,
    },
    body: JSON.stringify(body),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
  return data;
}

function goStep(step) {
  hideAlert();
  if (step >= 2 && !state.connectionsOk) return;
  if (step >= 3 && !state.preview) return;
  state.currentStep = step;
  document.querySelectorAll('.step-panel').forEach((el, idx) => {
    el.classList.toggle('hidden', (idx + 1) !== step);
  });
  document.querySelectorAll('.step-pill').forEach((el) => {
    const s = Number(el.dataset.step);
    el.classList.toggle('active', s === step);
    el.classList.toggle('done', s < step);
  });
  if (step === 4 && state.preview) {
    renderConfirmGate();
  }
}

document.querySelectorAll('.step-pill').forEach((pill) => {
  pill.addEventListener('click', () => goStep(Number(pill.dataset.step)));
});

async function bootstrap() {
  try {
    const data = await apiGet('bootstrap');
    state.csrfToken = data.csrf_token;
    state.connectionsOk = Boolean(data.has_connections);
    state.hasXfUpgrades = Boolean(data.has_xf_upgrades);
    state.vipPlans = data.vip_plans || [];
    state.defaultPlanId = data.default_plan_id;
    state.discoveredGroups = data.discovered_groups || [];
    applySourceTypeUi(data.source_type || 'mysql');
    document.getElementById('btnGoStep2').disabled = !state.connectionsOk;
    if (state.discoveredGroups.length > 0) {
      renderGroupMapping();
    }
  } catch (e) {
    showAlert('Başlatma hatası: ' + e.message, 'err');
  }
}

document.getElementById('btnTestConn').addEventListener('click', async () => {
  hideAlert();
  const btn = document.getElementById('btnTestConn');
  btn.disabled = true;
  btn.textContent = 'Test ediliyor...';

  try {
    const payload = {
      source_type: state.sourceType,
      db: {
        host: document.getElementById('dbHost').value,
        port: Number(document.getElementById('dbPort').value || 3306),
        database: document.getElementById('dbName').value,
        username: document.getElementById('dbUser').value,
        password: document.getElementById('dbPass').value,
      },
    };

    if (state.sourceType === 'mysql') {
      payload.xenforo_db = {
        host: document.getElementById('xfDbHost').value,
        port: Number(document.getElementById('xfDbPort').value || 3306),
        database: document.getElementById('xfDbName').value,
        username: document.getElementById('xfDbUser').value,
        password: document.getElementById('xfDbPass').value,
        prefix: document.getElementById('xfDbPrefix').value || 'xf_',
      };
    } else {
      payload.xenforo = {
        base_url: document.getElementById('xfBaseUrl').value,
        api_key: document.getElementById('xfApiKey').value,
        api_user_id: document.getElementById('xfApiUserId').value,
        ssl_verify: document.getElementById('xfSslVerify').checked,
      };
    }

    const res = await apiPost('test_connections', payload);

    state.connectionsOk = true;
    state.vipPlans = res.db.vip_plans || [];
    state.defaultPlanId = res.db.default_plan_id;
    state.hasXfUpgrades = res.source_type === 'mysql' && Boolean(res.xenforo.has_upgrade_table);
    document.getElementById('btnGoStep2').disabled = false;

    const diag = document.getElementById('connDiagnostics');
    const xf = res.xenforo;
    const db = res.db;
    const warningsHtml = (xf.warnings && xf.warnings.length)
      ? `<div class="alert warn"><strong>Uyarılar:</strong><ul>${xf.warnings.map((w) => `<li>${esc(w)}</li>`).join('')}</ul></div>`
      : '';

    if (res.source_type === 'mysql') {
      const schemeBadges = Object.entries(xf.password_schemes || {}).map(([scheme, cnt]) => {
        const isOk = scheme.toLowerCase().includes('core12');
        return `<span class="badge ${isOk ? 'ok' : 'warn'}">${esc(scheme)}: ${esc(cnt)}</span>`;
      }).join(' ') || '<span class="badge warn">Şifre şeması bulunamadı</span>';

      diag.innerHTML = `
        <div class="alert ok">
          <strong>Her iki MySQL bağlantısı da başarılı (salt-okunur doğrulandı).</strong><br>
          XenForo DB: Toplam <strong>${esc(xf.total_users)}</strong> üye • Uygun (aktif &amp; bansız): <strong>${esc(xf.eligible_users)}</strong> •
          Grup: <strong>${esc(xf.groups_count)}</strong> • Aktif Abonelik: <strong>${esc(xf.active_upgrades_count)}</strong><br>
          Hedef DB mevcut kullanıcı: <strong>${esc(db.users_count)}</strong> • VIP Planı: <strong>${esc(state.vipPlans.length)}</strong> •
          Geçmiş tablosu (<code>vip_subscriptions_history</code>): <strong>${db.has_vip_history_table ? 'Var' : 'Yok'}</strong>
          <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <span class="muted">Şifre şemaları:</span> ${schemeBadges}
          </div>
        </div>
        ${warningsHtml}
      `;
    } else {
      const total = xf.pagination?.total ?? '?';
      const lastPage = xf.pagination?.last_page ?? '?';
      const fieldBadges = [
        ['email', xf.has_email_field],
        ['user_group_id', xf.has_group_field],
        ['user_state', xf.has_state_field],
        ['is_banned', xf.has_banned_field],
      ].map(([k, ok]) => `<span class="badge ${ok ? 'ok' : 'err'}">${esc(k)}: ${ok ? 'OK' : 'EKSİK'}</span>`).join(' ');

      diag.innerHTML = `
        <div class="alert ok">
          <strong>Her iki bağlantı da başarılı (salt-okunur doğrulandı).</strong><br>
          XenForo API: <span class="mono">${esc(xf.api_base_url)}</span> • Yaklaşık üye: <strong>${esc(total)}</strong> (${esc(lastPage)} sayfa)<br>
          Hedef DB mevcut kullanıcı: <strong>${esc(db.users_count)}</strong> • VIP Planı: <strong>${esc(state.vipPlans.length)}</strong> •
          Geçmiş tablosu (<code>vip_subscriptions_history</code>): <strong>${db.has_vip_history_table ? 'Var' : 'Yok'}</strong>
          <div style="margin-top:8px;display:flex;flex-wrap:wrap;gap:6px;">${fieldBadges}</div>
        </div>
        ${warningsHtml}
      `;
    }
    diag.classList.remove('hidden');
  } catch (e) {
    state.connectionsOk = false;
    document.getElementById('btnGoStep2').disabled = true;
    showAlert('Bağlantı hatası: ' + e.message, 'err');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Bağlantıları Test Et (Salt-Okunur)';
  }
});

document.getElementById('btnGoStep2').addEventListener('click', () => goStep(2));

document.getElementById('btnCancelFetch').addEventListener('click', () => {
  state.fetchAborted = true;
});

document.getElementById('btnFetchUsers').addEventListener('click', async () => {
  hideAlert();
  state.fetchAborted = false;
  const btn = document.getElementById('btnFetchUsers');
  const cancelBtn = document.getElementById('btnCancelFetch');
  const statusEl = document.getElementById('fetchStatus');
  const bar = document.getElementById('fetchProgressBar');

  btn.disabled = true;
  if (state.sourceType === 'mysql') {
    bar.style.width = '30%';
    statusEl.textContent = 'XenForo MySQL tabloları okunuyor...';
    try {
      const res = await apiPost('fetch_mysql');
      bar.style.width = '100%';
      const st = res.stats || {};
      statusEl.textContent = `Toplam: ${res.fetched_total} • Şifresi uyumlu (bcrypt): ${st.bcrypt_compatible ?? 0} • Sıfırlama gereken: ${st.reset_required ?? 0}`;
      state.discoveredGroups = res.discovered_groups || [];
      renderGroupMapping();
      showAlert(`Toplam ${res.fetched_total} kullanıcı ve ${state.discoveredGroups.length} grup MySQL üzerinden çekildi (${st.bcrypt_compatible ?? 0} şifre uyumlu).`, 'ok');
    } catch (e) {
      bar.style.width = '0%';
      showAlert('MySQL okuma hatası: ' + e.message, 'err');
    } finally {
      btn.disabled = false;
    }
    return;
  }

  cancelBtn.classList.remove('hidden');
  bar.style.width = '2%';
  statusEl.textContent = 'Sayfa 1 çekiliyor...';

  try {
    let page = 1;
    let isLast = false;
    while (!isLast) {
      if (state.fetchAborted) {
        statusEl.textContent = 'Kullanıcı çekme işlemi durduruldu.';
        showAlert('Kullanıcı çekme işlemi kullanıcı tarafından durduruldu.', 'warn');
        break;
      }

      const res = await apiPost('fetch_page', { page, reset: page === 1 });
      const pct = Math.min(100, Math.round((res.current_page / Math.max(1, res.last_page)) * 100));
      bar.style.width = pct + '%';
      statusEl.textContent = `Sayfa ${res.current_page} / ${res.last_page} • Çekilen: ${res.fetched_total} (API toplam: ${res.total_reported})`;

      isLast = Boolean(res.is_last);
      if (isLast) {
        state.discoveredGroups = res.discovered_groups || [];
        renderGroupMapping();
        showAlert(`Toplam ${res.fetched_total} kullanıcı çekildi ve ${state.discoveredGroups.length} grup tespit edildi.`, 'ok');
      } else {
        page = res.current_page + 1;
      }
    }
  } catch (e) {
    showAlert('Kullanıcı çekme hatası: ' + e.message, 'err');
  } finally {
    btn.disabled = false;
    cancelBtn.classList.add('hidden');
  }
});

function renderGroupMapping() {
  const card = document.getElementById('groupMappingCard');
  const tbody = document.getElementById('groupMappingBody');
  if (!state.discoveredGroups.length) {
    card.classList.add('hidden');
    return;
  }

  const planOptions = state.vipPlans.flatMap((p) => {
    const isDefault = Number(p.id) === Number(state.defaultPlanId);
    const tag = p.is_active ? '' : ' (pasif)';
    const cycles = Array.isArray(p.cycles) ? p.cycles : [];
    if (cycles.length > 1) {
      return cycles.map((c, idx) => {
        const selected = isDefault && idx === 0 ? 'selected' : '';
        return `<option value="${esc(p.id)}:${esc(c.key)}" ${selected}>${esc(p.name)} (${esc(c.label)})${tag}</option>`;
      });
    }
    if (cycles.length === 1) {
      const c = cycles[0];
      const selected = isDefault ? 'selected' : '';
      const suffix = c.key === 'lifetime' ? '' : ` (${esc(c.label)})`;
      return [`<option value="${esc(p.id)}:${esc(c.key)}" ${selected}>${esc(p.name)}${suffix}${tag}</option>`];
    }
    const selected = isDefault ? 'selected' : '';
    return [`<option value="${esc(p.id)}" ${selected}>${esc(p.name)}${tag}</option>`];
  }).join('');

  tbody.innerHTML = state.discoveredGroups.map((g) => {
    const labelPlaceholder = g.api_title ? esc(g.api_title) : `Grup #${esc(g.group_id)} notu`;
    const samples = (g.samples || []).map(esc).join(', ');
    return `
      <tr data-group-id="${esc(g.group_id)}">
        <td class="mono"><strong>#${esc(g.group_id)}</strong></td>
        <td><input type="text" class="grp-label" value="${g.api_title ? esc(g.api_title) : ''}" placeholder="${labelPlaceholder}"></td>
        <td>
          <strong>${esc(g.eligible_users)}</strong> / ${esc(g.total_users)}
          <div class="muted">1°: ${esc(g.primary_count)} • 2°: ${esc(g.secondary_count)}</div>
        </td>
        <td class="muted">${samples || '-'}</td>
        <td>
          <select class="grp-action">
            <option value="default">Standart Üye (Varsayılan)</option>
            <option value="map">VIP Planına Eşle</option>
            <option value="skip">Bu Grubu Atla</option>
          </select>
        </td>
        <td>
          <select class="grp-plan" disabled>${planOptions}</select>
        </td>
        <td>
          <div style="display:flex;gap:6px;align-items:center;">
            <select class="grp-duration" disabled style="min-width:165px;">
              <option value="unlimited">Süresiz</option>
              <option value="plan_default">Plan Süresi</option>
              <option value="custom_days">Özel Gün</option>
              ${state.sourceType === 'mysql' ? '<option value="xf_upgrade_end">XenForo Abonelik Bitişi (Varsa)</option>' : ''}
            </select>
            <input type="number" class="grp-days hidden" min="1" value="30" style="width:74px;" title="Gün sayısı">
          </div>
        </td>
        <td>
          <input type="number" class="grp-priority" value="10" style="width:72px;" disabled>
        </td>
      </tr>
    `;
  }).join('');

  tbody.querySelectorAll('tr').forEach((tr) => {
    const actionEl = tr.querySelector('.grp-action');
    const planEl = tr.querySelector('.grp-plan');
    const durEl = tr.querySelector('.grp-duration');
    const daysEl = tr.querySelector('.grp-days');
    const prioEl = tr.querySelector('.grp-priority');

    const syncRow = () => {
      const act = actionEl.value;
      planEl.disabled = act !== 'map';
      durEl.disabled = act !== 'map';
      prioEl.disabled = act === 'default';
      daysEl.classList.toggle('hidden', !(act === 'map' && durEl.value === 'custom_days'));
    };
    const maybeDefaultDuration = () => {
      if (actionEl.value === 'map' && planEl.value.includes(':') && durEl.value === 'unlimited') {
        durEl.value = state.sourceType === 'mysql' ? 'xf_upgrade_end' : 'plan_default';
      }
      syncRow();
    };
    actionEl.addEventListener('change', maybeDefaultDuration);
    planEl.addEventListener('change', maybeDefaultDuration);
    durEl.addEventListener('change', syncRow);
  });

  card.classList.remove('hidden');
}

document.getElementById('btnBuildPreview').addEventListener('click', async () => {
  hideAlert();
  const btn = document.getElementById('btnBuildPreview');
  btn.disabled = true;
  btn.textContent = 'Önizleme hazırlanıyor...';

  try {
    const rules = {};
    document.querySelectorAll('#groupMappingBody tr').forEach((tr) => {
      const gid = Number(tr.dataset.groupId);
      const act = tr.querySelector('.grp-action').value;
      if (act === 'default') return;
      const rawPlan = String(tr.querySelector('.grp-plan').value || '');
      const [planIdStr, cycleKey] = rawPlan.split(':');
      rules[gid] = {
        group_id: gid,
        action: act,
        vip_plan_id: Number(planIdStr || 0),
        vip_billing_cycle: cycleKey || null,
        duration_mode: tr.querySelector('.grp-duration').value,
        custom_days: Number(tr.querySelector('.grp-days').value || 0),
        priority: Number(tr.querySelector('.grp-priority').value || 0),
      };
    });

    const res = await apiPost('preview', {
      group_rules: rules,
      options: {
        use_xf_avatar: document.getElementById('optUseXfAvatar').checked,
      },
    });

    state.preview = res.preview;
    state.excludedXfIds = new Set();
    renderPreview();
    goStep(3);
  } catch (e) {
    showAlert('Önizleme hatası: ' + e.message, 'err');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Dry-Run Önizleme Oluştur →';
  }
});

function renderPreview() {
  const p = state.preview;
  const c = p.counts;
  const effectiveReady = p.ready.filter((r) => !state.excludedXfIds.has(Number(r.xf_user_id))).length;

  document.getElementById('previewStats').innerHTML = [
    ['Toplam Çekilen', c.total_fetched, ''],
    ['Aktarılacak (Seçili)', effectiveReady, 'color:#86efac'],
    ['Şifresi Korunacak', c.password_preserved ?? 0, 'color:#86efac'],
    ['Şifre Sıfırlama', c.password_reset_required ?? 0, 'color:#fcd34d'],
    ['Atlanacak (Toplam)', c.skipped + state.excludedXfIds.size, 'color:#fcd34d'],
    ['Banlı', c.banned, 'color:#fca5a5'],
    ['E-posta Onaysız', c.unverified_email, 'color:#fca5a5'],
    ['Çakışan (DB)', c.duplicate_email_db + c.duplicate_name_db, 'color:#93c5fd'],
    ['Grup Atlanan', c.group_skipped, ''],
  ].map(([label, val, style]) => `
    <div class="stat">
      <div class="label">${esc(label)}</div>
      <div class="value" style="${style}">${esc(val)}</div>
    </div>
  `).join('');

  const chips = Object.entries(p.vip_distribution || {}).map(([name, cnt]) =>
    `<span class="badge info">${esc(name)}: ${esc(cnt)}</span>`
  ).join('');
  document.getElementById('vipDistChips').innerHTML = chips;

  renderPreviewTable();
}

function renderPreviewTable() {
  const p = state.preview;
  const q = document.getElementById('previewSearch').value.trim().toLowerCase();
  const filter = document.getElementById('previewFilter').value;

  const combined = [
    ...p.ready.map((r) => ({ ...r, _status: 'ready' })),
    ...p.skipped.map((s) => ({ ...s, _status: 'skipped' })),
  ];

  const filtered = combined.filter((row) => {
    if (filter === 'ready' && row._status !== 'ready') return false;
    if (filter === 'invalid' && !['invalid_email', 'invalid_username'].includes(row.reason_code)) return false;
    if (!['all', 'ready', 'invalid'].includes(filter) && row.reason_code !== filter) return false;
    if (q) {
      const hay = `${row.name || ''} ${row.email || ''} ${row.xf_user_id || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  const maxDisplay = 500;
  const slice = filtered.slice(0, maxDisplay);
  document.getElementById('previewVisibleCount').textContent =
    filtered.length > maxDisplay
      ? `${filtered.length} kayıttan ilk ${maxDisplay} tanesi gösteriliyor`
      : `${filtered.length} kayıt gösteriliyor`;

  const tbody = document.getElementById('previewTableBody');
  tbody.innerHTML = slice.map((row) => {
    const groups = (row.group_ids || []).map((g) => '#' + g).join(', ') || '-';
    if (row._status === 'ready') {
      const checked = !state.excludedXfIds.has(Number(row.xf_user_id)) ? 'checked' : '';
      const pwBadge = row.password_preserved
        ? '<span class="badge ok">Korundu</span>'
        : '<span class="badge warn">Sıfırlama</span>';
      const cycleLabel = row.vip_billing_cycle
        ? (row.vip_billing_cycle === 'lifetime' ? 'Lifetime' : `${row.vip_billing_cycle} Aylık`)
        : '';
      const planText = cycleLabel ? `${row.vip_plan} (${cycleLabel})` : row.vip_plan;
      return `
        <tr>
          <td><input type="checkbox" class="row-toggle" data-xf-id="${esc(row.xf_user_id)}" ${checked}></td>
          <td><span class="badge ok">Hazır</span></td>
          <td class="mono">${esc(row.xf_user_id)}</td>
          <td>${esc(row.name)}</td>
          <td>${esc(row.email)}</td>
          <td class="mono">${esc(groups)}</td>
          <td>${pwBadge}</td>
          <td>${esc(planText)}</td>
          <td class="muted">${esc(row.vip_expires_at || 'Süresiz')}${row.vip_starts_at ? `<div style="font-size:11px;opacity:.75;">Başl: ${esc(row.vip_starts_at)}</div>` : ''}</td>
        </tr>
      `;
    }
    const badgeClass = ['banned', 'unverified_email', 'invalid_email', 'invalid_username'].includes(row.reason_code) ? 'err' : 'warn';
    return `
      <tr>
        <td>—</td>
        <td><span class="badge ${badgeClass}">Atla</span></td>
        <td class="mono">${esc(row.xf_user_id)}</td>
        <td>${esc(row.name || '-')}</td>
        <td>${esc(row.email || '-')}</td>
        <td class="mono">${esc(groups)}</td>
        <td class="muted">—</td>
        <td colspan="2" class="muted">${esc(row.reason_label)}</td>
      </tr>
    `;
  }).join('');

  tbody.querySelectorAll('.row-toggle').forEach((chk) => {
    chk.addEventListener('change', () => {
      const id = Number(chk.dataset.xfId);
      if (chk.checked) {
        state.excludedXfIds.delete(id);
      } else {
        state.excludedXfIds.add(id);
      }
      renderPreview();
    });
  });

  const effectiveReady = p.ready.filter((r) => !state.excludedXfIds.has(Number(r.xf_user_id))).length;
  document.getElementById('btnGoStep4').disabled = effectiveReady === 0;
}

document.getElementById('previewSearch').addEventListener('input', renderPreviewTable);
document.getElementById('previewFilter').addEventListener('change', renderPreviewTable);
document.getElementById('btnGoStep4').addEventListener('click', () => goStep(4));

function renderConfirmGate() {
  const p = state.preview;
  const readyRows = p.ready.filter((r) => !state.excludedXfIds.has(Number(r.xf_user_id)));
  const nonStdCount = readyRows.filter((r) => r.is_non_standard_vip).length;
  const preservedPwCount = readyRows.filter((r) => r.password_preserved).length;
  const resetPwCount = readyRows.length - preservedPwCount;

  document.getElementById('confirmSummary').innerHTML = `
    <strong>Dikkat — Onay Bekleyen İşlem:</strong><br>
    Toplam <strong>${esc(readyRows.length)}</strong> yeni kullanıcı hedef veritabanındaki <code>users</code> tablosuna eklenecek.<br>
    Şifresi aynen taşınacak: <strong>${esc(preservedPwCount)}</strong> • Şifre sıfırlama gerekecek: <strong>${esc(resetPwCount)}</strong>.<br>
    Standart dışı VIP planına sahip kullanıcı sayısı: <strong>${esc(nonStdCount)}</strong>.<br>
    Manuel çıkarılan: <strong>${esc(state.excludedXfIds.size)}</strong> • Otomatik elenen (banlı/onaysız/çakışan/grup): <strong>${esc(p.counts.skipped)}</strong>.<br>
    Mevcut kullanıcılardan hiçbirine <code>UPDATE</code> veya <code>DELETE</code> uygulanmaz. Hata durumunda tüm işlem geri alınır (rollback).
  `;

  document.getElementById('confirmCard').classList.remove('hidden');
  document.getElementById('resultCard').classList.add('hidden');
  document.getElementById('chkFinalConfirm').checked = false;
  document.getElementById('txtConfirmWord').value = '';
  syncExecuteBtn();
}

function syncExecuteBtn() {
  const ok = document.getElementById('chkFinalConfirm').checked
    && document.getElementById('txtConfirmWord').value.trim() === 'ONAYLIYORUM';
  document.getElementById('btnExecuteImport').disabled = !ok;
}

document.getElementById('chkFinalConfirm').addEventListener('change', syncExecuteBtn);
document.getElementById('txtConfirmWord').addEventListener('input', syncExecuteBtn);

document.getElementById('btnExecuteImport').addEventListener('click', async () => {
  hideAlert();
  const btn = document.getElementById('btnExecuteImport');
  btn.disabled = true;
  btn.textContent = 'Aktarılıyor...';

  try {
    const res = await apiPost('execute', {
      confirm_checked: document.getElementById('chkFinalConfirm').checked,
      confirm_text: document.getElementById('txtConfirmWord').value.trim(),
      preview_hash: state.preview.preview_hash,
      excluded_xf_ids: Array.from(state.excludedXfIds),
      write_vip_history: document.getElementById('chkWriteVipHistory').checked,
    });

    const rep = res.report;
    const s = rep.summary;
    state.preview = null;
    state.excludedXfIds = new Set();

    document.getElementById('confirmCard').classList.add('hidden');
    document.getElementById('resultCard').classList.remove('hidden');
    document.getElementById('resultStats').innerHTML = [
      ['Eklenen Kullanıcı', s.inserted_count, 'color:#86efac'],
      ['Şifresi Korunan', s.preserved_password_count ?? 0, 'color:#86efac'],
      ['Şifre Sıfırlama Gereken', s.random_password_count ?? 0, 'color:#fcd34d'],
      ['VIP Geçmiş Kaydı', s.history_count, 'color:#93c5fd'],
      ['Önizlemede Atlanan', s.skipped_in_preview_count, 'color:#fcd34d'],
      ['Aktarım Anında Atlanan', s.skipped_at_commit_count, ''],
      ['Manuel Çıkarılan', s.manual_excluded_count, ''],
    ].map(([label, val, style]) => `
      <div class="stat">
        <div class="label">${esc(label)}</div>
        <div class="value" style="${style}">${esc(val)}</div>
      </div>
    `).join('');

    document.getElementById('resultMessage').textContent =
      `İşlem ${rep.executed_at} tarihinde transaction içinde güvenle tamamlandı. İsterseniz JSON veya CSV raporunu indirebilirsiniz.`;
  } catch (e) {
    showAlert('Aktarım hatası: ' + e.message, 'err');
    btn.textContent = 'Onayla ve Veritabanına Aktar';
    syncExecuteBtn();
  }
});

async function resetAll() {
  try {
    const res = await apiPost('reset_session');
    state.csrfToken = res.csrf_token;
    state.connectionsOk = false;
    state.vipPlans = [];
    state.defaultPlanId = null;
    state.discoveredGroups = [];
    state.preview = null;
    state.excludedXfIds = new Set();
    document.getElementById('btnGoStep2').disabled = true;
    document.getElementById('connDiagnostics').classList.add('hidden');
    document.getElementById('groupMappingCard').classList.add('hidden');
    document.getElementById('fetchProgressBar').style.width = '0%';
    document.getElementById('fetchStatus').textContent = '';
    document.getElementById('xfApiKey').value = '';
    document.getElementById('xfDbPass').value = '';
    document.getElementById('dbPass').value = '';
    applySourceTypeUi('mysql');
    goStep(1);
    showAlert('Oturum ve hafızadaki tüm bilgiler temizlendi.', 'ok');
  } catch (e) {
    showAlert('Temizleme hatası: ' + e.message, 'err');
  }
}

document.getElementById('btnResetSession').addEventListener('click', resetAll);
document.getElementById('btnNewSession').addEventListener('click', resetAll);

bootstrap();
</script>
</body>
</html>
