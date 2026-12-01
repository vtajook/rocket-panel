<?php if (!empty($agencySummary)) { enqueueStyleHeader(assets("css/agency.css")); ?>
<a href="<?= baseUrl('agency') ?>" class="text-decoration-none">
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="card ag-stat"><div class="card-body p-2"><div class="ag-stat-title">نمایندگان</div><div class="ag-stat-value ag-num"><?= (int) $agencySummary['agents'] ?></div></div></div></div>
    <div class="col-6 col-md-3"><div class="card ag-stat"><div class="card-body p-2"><div class="ag-stat-title">جمع موجودی کیف پول‌ها</div><div class="ag-stat-value ag-num"><?= number_format($agencySummary['sum']) ?></div></div></div></div>
    <div class="col-6 col-md-3"><div class="card ag-stat"><div class="card-body p-2"><div class="ag-stat-title">فروش ۳۰ روز اخیر</div><div class="ag-stat-value ag-num"><?= (int) $agencySummary['sales30'] ?></div></div></div></div>
    <div class="col-6 col-md-3"><div class="card ag-stat"><div class="card-body p-2"><div class="ag-stat-title">درخواست‌های باز</div><div class="ag-stat-value ag-num"><?= (int) $agencySummary['pending'] ?></div></div></div></div>
</div>
</a>
<?php } ?>
<style>
    .custom-card {
        display: flex;
        flex-direction: column;
        justify-content: space-around;
    }

    .card {
        position: relative;
    }

    .widget-title {
        font-size: 14px;
    }

    .widget-icon {
        line-height: 15px;
    }
</style>
<div class="row gx-3">
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3">کل کاربران</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-primary"><?= $totalData["users"]["all"] ?></h5>
                    <span class="widget-icon fs-3 text-primary">
                        <?= inlineIcon("users") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users/online") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3">کاربران آنلاین</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-success"><?= $totalData["users"]["online"] ?></h5>
                    <span class="widget-icon fs-3 text-success">
                        <?= inlineIcon("earth-americas") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users?status=active") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3">کاربران فعال</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-info"><?= $totalData["users"]["active"] ?></h5>
                    <span class="widget-icon fs-3 text-info">
                        <?= inlineIcon("users-line") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users?status=de_active") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3">کاربران غیر فعال</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-warning"><?= $totalData["users"]["inActive"] ?></h5>
                    <span class="widget-icon fs-3 text-warning">
                        <?= inlineIcon("users-slash") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users?status=expiry_traffic") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3"> کاربران انقضای ترافیک</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-danger"><?= $totalData["users"]["expiryTraffic"] ?></h5>
                    <span class="widget-icon fs-3 text-danger">
                        <?= inlineIcon("cloud-slash") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-lg-4 col-xl-2 mb-4">
        <a href="<?= baseUrl("users?status=expiry_date") ?>" class="card">
            <div class="card-body">
                <h6 class="widget-title mb-3"> کاربران انقضای تاریخ</h6>
                <div class="d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-danger"><?= $totalData["users"]["expiryDate"] ?></h5>
                    <span class="widget-icon fs-3 text-danger">
                        <?= inlineIcon("calendar") ?>
                    </span>
                </div>
            </div>
        </a>
    </div>
</div>
<div class="row gx-3">
    <div class="col-12 mb-4">
        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap">
                    <h6 class="widget-title mb-2">سرعت لحظه‌ای ترافیک سرور</h6>
                    <span class="small text-muted" id="liveState">در حال اتصال...</span>
                </div>
                <div class="d-flex flex-wrap align-items-center" style="gap:24px">
                    <div style="min-width:130px" dir="ltr">
                        <div class="small text-muted">دانلود (به سمت کاربران) ↓</div>
                        <div class="fs-5 fw-bold text-success" id="liveTx">0 B/s</div>
                    </div>
                    <div style="min-width:130px" dir="ltr">
                        <div class="small text-muted">آپلود (از سمت کاربران) ↑</div>
                        <div class="fs-5 fw-bold text-primary" id="liveRx">0 B/s</div>
                    </div>
                    <div style="flex:1;min-width:200px;height:70px;position:relative"><canvas id="liveChart" style="position:absolute;left:0;top:0;width:100%;height:70px;display:block"></canvas></div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var rxEl = document.getElementById('liveRx'), txEl = document.getElementById('liveTx'),
        st = document.getElementById('liveState'), cv = document.getElementById('liveChart');
    if (!rxEl || !cv) return;
    var url = '<?= baseUrl("ajax/speed") ?>', last = null, H = [], MAX = 60, fails = 0;
    function fmt(b) {
        var u = ['B/s', 'KB/s', 'MB/s', 'GB/s'], i = 0;
        while (b >= 1024 && i < 3) { b /= 1024; i++; }
        return (i ? b.toFixed(2) : Math.round(b)) + ' ' + u[i];
    }
    function draw() {
        var w = cv.parentNode.clientWidth || 300, h = 70, d = window.devicePixelRatio || 1;
        cv.width = w * d; cv.height = h * d;
        var c = cv.getContext('2d'); c.scale(d, d); c.clearRect(0, 0, w, h);
        var mx = 1; H.forEach(function (p) { mx = Math.max(mx, p[0], p[1]); });
        [[1, '#198754'], [0, '#0d6efd']].forEach(function (s) {
            c.beginPath(); c.strokeStyle = s[1]; c.lineWidth = 1.6;
            H.forEach(function (p, i) {
                var x = (i / (MAX - 1)) * w, y = h - 3 - (p[s[0]] / mx) * (h - 8);
                i ? c.lineTo(x, y) : c.moveTo(x, y);
            });
            c.stroke();
        });
    }
    function tick() {
        fetch(url, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
            fails = 0; st.textContent = 'هر ۲ ثانیه به‌روز می‌شود';
            if (last && j.t > last.t && j.rx >= last.rx && j.tx >= last.tx) {
                var dt = j.t - last.t, up = (j.rx - last.rx) / dt, down = (j.tx - last.tx) / dt;
                rxEl.textContent = fmt(up); txEl.textContent = fmt(down);
                H.push([down, up]); if (H.length > MAX) H.shift(); draw();
            }
            last = j;
        }).catch(function () { if (++fails > 2) st.textContent = 'ارتباط قطع شد'; });
    }
    tick(); setInterval(function () { if (!document.hidden) tick(); }, 2000);
})();
</script>
<div class="row gx-3">
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">مصرف RAM</h6>
                    <span class="widget-icon fs-3 text-primary">
                        <?= inlineIcon("memory") ?>
                    </span>
                </div>
                <div class="mt-2">
                    <div class="d-flex justify-content-between flex-row-reverse mt-1">
                        <div class="unicode-bidi-plain small"> <b><?= $ramData["total"] ?></b></div>
                        <div><?= $ramData["usage_percent"] ?>%</div>
                    </div>
                    <div class="progress" style="height: 5px;">
                        <div class="progress-bar" style="background-color:<?= $ramData["usage_color"] ?>;color:<?= $ramData["usage_text_color"] ?>; width: <?= $ramData["usage_percent"] ?>%"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">مصرف CPU</h6>
                    <span class="widget-icon fs-3 text-info">
                        <?= inlineIcon("microchip") ?>
                    </span>
                </div>
                <div class="mt-2">
                    <div class="d-flex justify-content-between flex-row-reverse mt-1">
                        <div><span class="text-muted small">Cores:</span> <b><?= $cpuData["totalCores"] ?></b></div>
                        <div><?= $cpuData['loadAvg'] ?>%</div>
                    </div>

                    <div class="progress" style="height: 5px;">
                        <div class="progress-bar" style="color:<?= $cpuData["usage_text_color"] ?>;background-color:<?= $cpuData["usage_color"] ?>;width: <?= $cpuData['loadAvg'] ?>%"></div>
                    </div>
                </div>

            </div>
        </div>
    </div>
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">مصرف هارد</h6>
                    <span class="widget-icon fs-3 text-success">
                        <?= inlineIcon("hard-drive") ?>
                    </span>
                </div>
                <div class="mt-2">
                    <div class="d-flex justify-content-between flex-row-reverse mt-1">
                        <div class="unicode-bidi-plain small"><b><?= $diskData["total"] ?></b></div>
                        <div><?= $diskData['usage_percent'] ?>%</div>
                    </div>
                    <div class="progress" style="height: 5px;">
                        <div class="progress-bar" style="color:<?= $diskData["usage_text_color"] ?>;background-color:<?= $diskData["usage_color"] ?>;width: <?= $diskData['usage_percent'] ?>%"></div>
                    </div>
                </div>

            </div>
        </div>
    </div>
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">ترافیک سرور</h6>
                    <span class="widget-icon fs-3 text-primary">
                        <?= inlineIcon("server") ?>
                    </span>
                </div>
                <div class="mt-2">
                    <div class="fs-6">
                        <?= $serverTraffic["total"] ?>
                    </div>
                    <div class="d-flex justify-content-between">
                        <small title="دانلود" class="me-2">
                            <?= inlineIcon("download") ?> <?= $serverTraffic["download"] ?>
                        </small>
                        <small title="آپلود">
                            <?= inlineIcon("upload") ?> <?= $serverTraffic["upload"] ?>
                        </small>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">مصرف کاربران</h6>
                    <span class="widget-icon fs-3 text-warning">
                        <?= inlineIcon("users") ?>
                    </span>
                </div>
                <div class="mt-1 small">
                    <div class="d-flex justify-content-between"><span class="text-muted">کل</span><b class="unicode-bidi-plain"><?= $userTraffic["total"] ?></b></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">امروز</span><b class="unicode-bidi-plain"><?= $userUsage["today"] ?></b></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">دیروز</span><b class="unicode-bidi-plain"><?= $userUsage["yesterday"] ?></b></div>
                    <div class="d-flex justify-content-between"><span class="text-muted">ماهانه (۳۰ روز)</span><b class="unicode-bidi-plain"><?= $userUsage["month"] ?></b></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-4 col-lg-4 col-xl-2 mb-4">
        <div class="card h-100">
            <div class="card-body custom-card ">
                <div class="d-flex justify-content-between align-items-center">
                    <h6 class="widget-title mb-2">آپ تایم سرور</h6>
                    <button title="ریبوت سیستم عامل" class="rounded-circle btn btn-sm btn-danger btn-reboot-server">
                        <?= inlineIcon("power-off") ?>
                    </button>
                </div>
                <div class="mt-2 d-flex justify-content-between align-items-center">
                    <h6 class="small"><?= $uptime ?></h6>

                </div>
            </div>
        </div>
    </div>
</div>