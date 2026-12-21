<?php
/**
 * AIM PSS - Sales Pipeline
 * Read-only report. Source of truth: sales_activities.prospect_type.
 * Reuses authentication, PDO, and visibility rules in activity_common.php.
 */
require_once __DIR__ . '/activity_common.php';

$pipelineStages = ['Suspect', 'Prospect', 'Hot Prospect', 'Deal', 'Lost Deal'];
$pipelineClasses = [
    'Suspect' => 'suspect',
    'Prospect' => 'prospect',
    'Hot Prospect' => 'hot-prospect',
    'Deal' => 'deal',
    'Lost Deal' => 'lost-deal'
];
$pipelineRows = [];
$pipelineSales = [];
$pipelineError = '';
$pipelineWarning = '';
$pipelineRefsReady = true;

function pipelineText($value): string
{
    $value = trim((string)($value ?? ''));
    return $value === '' ? '—' : $value;
}
function pipelineCompany(array $row): string
{
    $name = trim((string)($row['company_name'] ?? ''));
    $type = trim((string)($row['business_type'] ?? ''));
    if ($name === '') return '—';
    return $name . ($type !== '' ? ', ' . $type : '');
}
function pipelineSector(array $row): string
{
    $sector = trim((string)($row['business_sector'] ?? ''));
    $other = trim((string)($row['business_sector_other'] ?? ''));
    return $sector === 'Lainnya' && $other !== '' ? $sector . ': ' . $other : pipelineText($sector);
}
function pipelineCount($count): string
{
    return number_format((int)$count, 0, ',', '.');
}

try {
    // Apply the EXACT same server-side visibility as Sales Activity before any client filtering.
    // Join by stable primary key, never by the resequenced display Activity Number.
    $pipelineSql = 'SELECT src.*, ref.quotation_number AS pipeline_quotation_number,
        ref.so_number AS pipeline_so_number
        FROM (' . $base . ' WHERE ' . $visibility . ') AS src
        LEFT JOIN sales_pipeline_refs ref ON ref.activity_id=src.id
        ORDER BY src.created_at DESC, src.id DESC';
    $pipelineRows = $pdo->query($pipelineSql)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('AIM PSS Sales Pipeline: ' . $e->getMessage());
    // Keep the actual activity report available even before the optional reference migration.
    try {
        $pipelineRows = $pdo->query($base . ' WHERE ' . $visibility . ' ORDER BY s.created_at DESC,s.id DESC')->fetchAll(PDO::FETCH_ASSOC);
        $pipelineRefsReady = false;
        $pipelineWarning = 'Referensi Quotation/SO belum dapat dimuat. Jalankan migrasi sales_pipeline.sql dan periksa struktur database.';
    } catch (Throwable $fallback) {
        error_log('AIM PSS Sales Pipeline fallback: ' . $fallback->getMessage());
        $pipelineError = 'Data Sales Pipeline belum dapat dimuat. Periksa Sales Activity, Account Management, dan konfigurasi database.';
        $pipelineRows = [];
    }
}

$pipelineSummary = array_fill_keys($pipelineStages, 0);
foreach ($pipelineRows as $row) {
    $stage = (string)($row['prospect_type'] ?? '');
    if (isset($pipelineSummary[$stage])) $pipelineSummary[$stage]++;
    $sid = (int)($row['sales_id'] ?? 0);
    if ($sid > 0) $pipelineSales[$sid] = trim((string)($row['sales_name'] ?? '')) ?: ('User #' . $sid);
}
natcasesort($pipelineSales);
$pipelineTotal = count($pipelineRows);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales Pipeline | AIM PSS</title>
    <link rel="icon" type="image/png" href="images/favicon.png">
    <link rel="stylesheet" href="css/dashboard.css">
    <link rel="stylesheet" href="css/sidebar.css">
    <link rel="stylesheet" href="css/account-management.css">
    <link rel="stylesheet" href="css/sales-pipeline.css?v=1.1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body class="sales-pipeline-page">
<div class="app-shell">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="content user-management-content">
        <div class="sp-page">
            <header class="um-heading sp-heading">
                <h1>Sales Pipeline</h1>
                <p>Pantau perkembangan prospek dari Sales Activity.</p>
            </header>

            <?php if ($pipelineError): ?><div class="sp-notice error" role="alert"><?= act_h($pipelineError) ?></div><?php endif; ?>
            <?php if ($pipelineWarning): ?><div class="sp-notice warning" role="alert"><?= act_h($pipelineWarning) ?></div><?php endif; ?>

            <section class="sp-summary" aria-label="Ringkasan jenis prospek">
                <?php foreach ($pipelineStages as $stage):
                    $count = $pipelineSummary[$stage];
                    $percent = $pipelineTotal ? $count * 100 / $pipelineTotal : 0;
                ?>
                    <button type="button" class="sp-stat <?= act_h($pipelineClasses[$stage]) ?>" data-sp-stage="<?= act_h($stage) ?>" aria-pressed="false"
                        <?= $pipelineError ? 'disabled' : '' ?>>
                        <span class="sp-stat-label"><?= act_h($stage) ?></span>
                        <strong data-sp-count><?= $pipelineError ? '—' : pipelineCount($count) ?></strong>
                        <div class="sp-stat-bottom">
                            <div class="sp-meter" aria-hidden="true"><i data-sp-meter style="width:<?= number_format($percent, 4, '.', '') ?>%"></i></div>
                            <small data-sp-percent><?= $pipelineError ? '—' : number_format($percent, 1, ',', '.') . '%' ?></small>
                        </div>
                    </button>
                <?php endforeach; ?>
            </section>

            <section class="um-users-card sp-panel">
                <div class="sp-panel-heading">
                    <div>
                        <h2>Daftar Sales Pipeline</h2>
                        <p><span id="spScopeTotal"><?= $pipelineError ? '—' : pipelineCount($pipelineTotal) ?></span> aktivitas · Data mengikuti Sales Activity</p>
                    </div>
                    <button type="button" class="sp-reset" id="spReset">Reset Filter</button>
                </div>

                <div class="sp-toolbar" aria-label="Filter Sales Pipeline">
                    <label class="sp-search">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></svg>
                        <input id="spSearch" type="search" placeholder="Cari perusahaan atau nomor..." aria-label="Cari Sales Pipeline">
                    </label>
                    <div class="sp-month">
                        <label for="spMonth" id="spMonthLabel">Pilih Bulan</label>
                        <input id="spMonth" type="month" aria-label="Pilih bulan input Sales Activity" placeholder="YYYY-MM">
                        <button type="button" id="spClearMonth" title="Hapus filter bulan" aria-label="Hapus filter bulan" hidden>×</button>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4m8-4v4M3 10h18"/></svg>
                    </div>
                    <select id="spProspect" class="sp-select" aria-label="Filter jenis prospek">
                        <option value="">Semua Prospek</option>
                        <?php foreach ($pipelineStages as $stage): ?><option value="<?= act_h($stage) ?>"><?= act_h($stage) ?></option><?php endforeach; ?>
                    </select>
                    <select id="spSales" class="sp-select sp-sales-select" aria-label="Filter sales">
                        <option value="">Semua Sales</option>
                        <?php foreach ($pipelineSales as $sid => $name): ?><option value="<?= (int)$sid ?>"><?= act_h($name) ?></option><?php endforeach; ?>
                    </select>
                </div>

                <div class="sp-table-wrap">
                    <table class="sp-table" id="spTable">
                        <colgroup>
                            <col class="sp-col-number">
                            <col class="sp-col-company">
                            <col class="sp-col-sector">
                            <col class="sp-col-type">
                            <col class="sp-col-ref">
                            <col class="sp-col-ref">
                            <col class="sp-col-stage">
                            <col class="sp-col-sales">
                        </colgroup>
                        <thead>
                            <tr>
                                <th scope="col">Activity Number</th>
                                <th scope="col">Nama Perusahaan</th>
                                <th scope="col">Sektor Usaha</th>
                                <th scope="col">Tipe Customer</th>
                                <th scope="col">Quotation Number</th>
                                <th scope="col">SO Number</th>
                                <th scope="col">Jenis Prospek</th>
                                <th scope="col">Nama Sales</th>
                            </tr>
                        </thead>
                        <tbody id="spRows">
                            <?php foreach ($pipelineRows as $row):
                                $id = (int)$row['id'];
                                $stage = (string)($row['prospect_type'] ?? '');
                                $company = pipelineCompany($row);
                                $sector = pipelineSector($row);
                                $quote = pipelineText($row['pipeline_quotation_number'] ?? null);
                                $so = pipelineText($row['pipeline_so_number'] ?? null);
                                $month = substr((string)($row['created_at'] ?? ''), 0, 7);
                                $salesId = (int)($row['sales_id'] ?? 0);
                                $salesName = $pipelineSales[$salesId] ?? pipelineText($row['sales_name'] ?? null);
                                $searchable = implode(' ', [$row['activity_number'] ?? '', $company, $sector, $row['customer_type'] ?? '', $quote, $so, $stage, $salesName]);
                                ?>
                                <tr data-sp-row data-month="<?= act_h($month) ?>" data-stage="<?= act_h($stage) ?>" data-sales="<?= (int)($row['sales_id'] ?? 0) ?>" data-search="<?= act_h($searchable) ?>">
                                    <td>
                                        <a class="sp-number" href="detailaktivitas?id=<?= $id ?>" title="Buka Detail Aktivitas"><?= act_h(pipelineText($row['activity_number'] ?? null)) ?></a>
                                    </td>
                                    <td class="sp-company"><?= act_h($company) ?></td>
                                    <td><?= act_h($sector) ?></td>
                                    <td><span class="sp-customer-type"><?= act_h(pipelineText($row['customer_type'] ?? null)) ?></span></td>
                                    <td class="sp-ref <?= $quote === '—' ? 'sp-missing' : '' ?>"><?= act_h($quote) ?></td>
                                    <td class="sp-ref <?= $so === '—' ? 'sp-missing' : '' ?>"><?= act_h($so) ?></td>
                                    <td class="sp-stage-cell"><span class="sp-stage <?= act_h($pipelineClasses[$stage] ?? 'unknown') ?>"><?= act_h(pipelineText($stage)) ?></span></td>
                                    <td class="sp-sales-name"><?= act_h($salesName) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="spEmpty" <?= $pipelineRows ? 'hidden' : '' ?>>
                                <td colspan="8" class="sp-empty">
                                    <span class="sp-empty-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19V5m0 14h16M8 15l4-4 3 2 4-6"/></svg></span>
                                    <strong id="spEmptyTitle"><?= $pipelineError ? 'Data belum dapat dimuat' : 'Belum ada Sales Activity' ?></strong>
                                    <span id="spEmptyText"><?= $pipelineError ? 'Periksa database lalu muat ulang halaman.' : 'Sales Activity yang Anda miliki akan muncul otomatis di sini.' ?></span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="sp-table-footer">
                    <div class="sp-rows-control">
                        <label for="spRowsPerPage">Baris per halaman</label>
                        <select id="spRowsPerPage"><option value="10">10</option><option value="25">25</option><option value="50">50</option></select>
                        <span id="spRowCount" aria-live="polite"><?php if ($pipelineError): ?>—<?php else: ?><?= $pipelineTotal ? '1–'.min(10,$pipelineTotal) : '0–0' ?> dari <?= pipelineCount($pipelineTotal) ?> aktivitas<?php endif; ?></span>
                    </div>
                    <nav id="spPagination" class="sp-pagination" aria-label="Halaman tabel"></nav>
                </div>
                <?php if ($pipelineRefsReady && !$pipelineError): ?><p class="sp-note">Quotation Number dan SO Number akan terisi setelah direferensikan oleh modul terkait.</p><?php endif; ?>
            </section>
        </div>
    </main>
    </div>
</div>
<script>
(() => {
    const page = document.querySelector('.sp-page');
    if (!page) return;
    const rows = Array.from(page.querySelectorAll('[data-sp-row]'));
    const statButtons = Array.from(page.querySelectorAll('[data-sp-stage]'));
    const search = document.getElementById('spSearch');
    const month = document.getElementById('spMonth');
    const monthLabel = document.getElementById('spMonthLabel');
    const monthBox = month.closest('.sp-month');
    const clearMonth = document.getElementById('spClearMonth');
    const prospect = document.getElementById('spProspect');
    const sales = document.getElementById('spSales');
    const pageSize = document.getElementById('spRowsPerPage');
    const pagination = document.getElementById('spPagination');
    const empty = document.getElementById('spEmpty');
    const emptyTitle = document.getElementById('spEmptyTitle');
    const emptyText = document.getElementById('spEmptyText');
    const hasLoadError = <?= $pipelineError ? 'true' : 'false' ?>;
    const numberFormat = new Intl.NumberFormat('id-ID');
    const percentFormat = new Intl.NumberFormat('id-ID', {minimumFractionDigits:1, maximumFractionDigits:1});
    let currentPage = 1;
    if (month.type !== 'month') monthBox.classList.add('sp-month-fallback');

    function syncMonth() {
        const valid = /^\d{4}-(0[1-9]|1[0-2])$/.test(month.value);
        monthLabel.textContent = valid
            ? new Intl.DateTimeFormat('id-ID', {month:'short',year:'numeric',timeZone:'UTC'}).format(new Date(month.value+'-01T00:00:00Z'))
            : 'Pilih Bulan';
        clearMonth.hidden = !month.value;
    }
    function updateStats(scoped) {
        const counts = new Map(statButtons.map(button => [button.dataset.spStage, 0]));
        scoped.forEach(row => {
            const stage = row.dataset.stage;
            if (counts.has(stage)) counts.set(stage, counts.get(stage) + 1);
        });
        statButtons.forEach(button => {
            const value = counts.get(button.dataset.spStage) || 0;
            const share = scoped.length ? value * 100 / scoped.length : 0;
            button.setAttribute('aria-pressed', String(button.dataset.spStage === prospect.value));
            if (!hasLoadError) {
                button.querySelector('[data-sp-count]').textContent = numberFormat.format(value);
                button.querySelector('[data-sp-percent]').textContent = percentFormat.format(share)+'%';
                button.querySelector('[data-sp-meter]').style.width = share+'%';
            }
        });
        if (!hasLoadError) document.getElementById('spScopeTotal').textContent = numberFormat.format(scoped.length);
    }
    function render() {
        syncMonth();
        const term = search.value.trim().toLocaleLowerCase('id-ID');
        // Stage cards report counts by search/month/sales; selected stage filters only the table.
        const scoped = rows.filter(row =>
            (!term || row.dataset.search.toLocaleLowerCase('id-ID').includes(term)) &&
            (!month.value || row.dataset.month === month.value) &&
            (!sales.value || row.dataset.sales === sales.value)
        );
        updateStats(scoped);
        const filtered = scoped.filter(row => !prospect.value || row.dataset.stage === prospect.value);
        const size = Number(pageSize.value) || 10;
        const pages = Math.max(1, Math.ceil(filtered.length / size));
        currentPage = Math.max(1, Math.min(currentPage,pages));
        const shown = new Set(filtered.slice((currentPage-1)*size,currentPage*size));
        rows.forEach(row => row.hidden = !shown.has(row));
        empty.hidden = filtered.length > 0;
        if (!hasLoadError) {
            emptyTitle.textContent = rows.length ? 'Data tidak ditemukan' : 'Belum ada Sales Activity';
            emptyText.textContent = rows.length ? 'Coba ubah atau reset filter.' : 'Sales Activity yang Anda miliki akan muncul otomatis di sini.';
            const start = filtered.length ? (currentPage-1)*size+1 : 0;
            const end = Math.min(currentPage*size,filtered.length);
            document.getElementById('spRowCount').textContent = numberFormat.format(start)+'–'+numberFormat.format(end)+' dari '+numberFormat.format(filtered.length)+' aktivitas';
        }
        pagination.replaceChildren();
        function addPage(label, number, disabled, active, ariaLabel) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.disabled = disabled;
            button.setAttribute('aria-label',ariaLabel);
            if (active) { button.className='active'; button.setAttribute('aria-current','page'); }
            button.addEventListener('click',() => {currentPage=number;render();});
            pagination.append(button);
        }
        addPage('‹',currentPage-1,currentPage<=1,false,'Halaman sebelumnya');
        const pageNumbers = [...new Set([1,...Array.from({length:5},(_,i)=>currentPage+i-2).filter(n=>n>1&&n<pages),pages])].sort((a,b)=>a-b);
        let previous=0;
        pageNumbers.forEach(n => {
            if (previous && n>previous+1) {const dots=document.createElement('span');dots.textContent='…';pagination.append(dots);}
            addPage(String(n),n,!filtered.length,n===currentPage,'Halaman '+n);
            previous=n;
        });
        addPage('›',currentPage+1,currentPage>=pages,false,'Halaman berikutnya');
    }
    [search,month,prospect,sales,pageSize].forEach(control => {
        const handle=()=>{currentPage=1;render();};
        control.addEventListener('input',handle);
        control.addEventListener('change',handle);
    });
    statButtons.forEach(button => button.addEventListener('click',()=>{
        prospect.value = prospect.value===button.dataset.spStage ? '' : button.dataset.spStage;
        currentPage=1;render();
    }));
    clearMonth.addEventListener('click',()=>{month.value='';currentPage=1;render();});
    document.getElementById('spReset').addEventListener('click',()=>{
        search.value='';month.value='';prospect.value='';sales.value='';currentPage=1;render();
    });
    render();
})();
</script>
</body>
</html>
