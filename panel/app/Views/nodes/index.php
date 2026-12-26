<?php
$fmtAgo = function ($ts) {
    if (!$ts) { return "—"; }
    $d = time() - (int) $ts;
    if ($d < 60) { return $d . " ثانیه پیش"; }
    if ($d < 3600) { return floor($d / 60) . " دقیقه پیش"; }
    if ($d < 86400) { return floor($d / 3600) . " ساعت پیش"; }
    return floor($d / 86400) . " روز پیش";
};
?>
<div class="custome-breadcrumb has-actions">
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= baseUrl("dashboard") ?>">داشبورد</a></li>
            <li class="breadcrumb-item active">نودها</li>
        </ol>
    </nav>
    <div class="actions">
        <button class="btn btn-primary btn-float-icon" id="btn-node-add" type="button">
            <?= inlineIcon("add", "icon") ?>
            افزودن نود
        </button>
    </div>
</div>

<div class="alert alert-info small">
    <b>نود</b> یک سرور دیگر است که کاربران SSH روی آن ساخته می‌شود؛ مصرف و آنلاین‌ها را خودِ نود می‌شمارد و این پنل (مستر) همه را یک‌جا مدیریت می‌کند.
    برای ساختن نود، روی سرور جدید این دستور را بزنید و آدرس، کلید و اثر انگشتی که آخر نصب چاپ می‌کند را اینجا وارد کنید:
    <div class="mt-1"><code dir="ltr" style="user-select:all">bash &lt;(curl -Ls https://raw.githubusercontent.com/vtajook/rocket-panel/main/install.sh) --node</code></div>
</div>

<div class="card">
    <div class="card-body table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>نام</th>
                    <th>آدرس برای مشتری</th>
                    <th>پورت SSH / UDP</th>
                    <th>کاربران</th>
                    <th>وضعیت</th>
                    <th>منابع</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><b>مستر (همین سرور)</b></td>
                    <td><?= htmlspecialchars(configHost()) ?></td>
                    <td><?= (int) getenv("PORT_SSH") ?> / <?= (int) getenv("PORT_UDP") ?></td>
                    <td><?= (int) $masterCount ?></td>
                    <td><span class="badge bg-success-subtle text-success-emphasis">فعال</span>
                        <?php if (!\App\Libraries\Nodes::defaultNodeId()) { ?><span class="badge bg-primary-subtle text-primary-emphasis">پیش‌فرض کاربران جدید</span><?php } ?>
                    </td>
                    <td>—</td>
                    <td>
                        <?php if (!empty($nodes)) { ?>
                        <button class="btn btn-sm btn-outline-secondary btn-node-moveall" data-id="0" data-name="مستر" type="button">انتقال همه</button>
                        <?php } ?>
                    </td>
                </tr>
                <?php foreach ($nodes as $n) {
                    $h  = isset($health[$n->id]) ? $health[$n->id] : null;
                    $up = $h && !empty($h["ok"]) && (time() - (int) $h["ts"]) < 60;
                    $info = $h && !empty($h["info"]) ? $h["info"] : [];
                ?>
                <tr data-id="<?= (int) $n->id ?>">
                    <td><b><?= htmlspecialchars($n->name) ?></b><div class="small text-muted" dir="ltr"><?= htmlspecialchars($n->api_url) ?></div></td>
                    <td><?= htmlspecialchars($n->address) ?></td>
                    <td><?= (int) $n->ssh_port ?> / <?= (int) $n->udp_port ?></td>
                    <td><?= isset($counts[(int) $n->id]) ? (int) $counts[(int) $n->id] : 0 ?></td>
                    <td>
                        <?php if ((int) $n->enabled !== 1) { ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis">غیرفعال</span>
                        <?php } elseif ($up) { ?>
                            <span class="badge bg-success-subtle text-success-emphasis">آنلاین</span>
                        <?php } else { ?>
                            <span class="badge bg-danger-subtle text-danger-emphasis">قطع</span>
                            <div class="small text-muted"><?= htmlspecialchars($h && !empty($h["error"]) ? $h["error"] : $n->last_error) ?></div>
                        <?php } ?>
                        <?php if ((int) $n->is_default === 1) { ?><span class="badge bg-primary-subtle text-primary-emphasis">پیش‌فرض کاربران جدید</span><?php } ?>
                        <div class="small text-muted">آخرین پاسخ: <?= $fmtAgo($n->last_seen) ?></div>
                    </td>
                    <td class="small">
                        <?php if ($info) { ?>
                            CPU load <?= htmlspecialchars((string) (isset($info["load1"]) ? $info["load1"] : "-")) ?>
                            · RAM <?= htmlspecialchars((string) (isset($info["mem_pct"]) ? $info["mem_pct"] : "-")) ?>٪
                            <div class="text-muted">آنلاین <?= (int) (isset($info["online"]) ? $info["online"] : 0) ?> · نسخه <?= htmlspecialchars((string) (isset($info["version"]) ? $info["version"] : "-")) ?></div>
                        <?php } else { echo "—"; } ?>
                    </td>
                    <td>
                        <div class="d-flex flex-wrap gap-1">
                            <button class="btn btn-sm btn-outline-primary btn-node-test" type="button">تست</button>
                            <button class="btn btn-sm btn-outline-secondary btn-node-edit" type="button"
                                data-node='<?= htmlspecialchars(json_encode(["id" => (int) $n->id, "name" => $n->name, "address" => $n->address, "api_url" => $n->api_url, "fingerprint" => $n->fingerprint, "ssh_port" => (int) $n->ssh_port, "udp_port" => (int) $n->udp_port]), ENT_QUOTES) ?>'>ویرایش</button>
                            <button class="btn btn-sm btn-outline-secondary btn-node-toggle" type="button"><?= (int) $n->enabled === 1 ? "غیرفعال" : "فعال" ?></button>
                            <button class="btn btn-sm btn-outline-secondary btn-node-default" type="button"><?= (int) $n->is_default === 1 ? "لغو پیش‌فرض" : "پیش‌فرض" ?></button>
                            <button class="btn btn-sm btn-outline-secondary btn-node-moveall" data-id="<?= (int) $n->id ?>" data-name="<?= htmlspecialchars($n->name) ?>" type="button">انتقال همه</button>
                            <button class="btn btn-sm btn-outline-danger btn-node-del" type="button">حذف</button>
                        </div>
                    </td>
                </tr>
                <?php } ?>
            </tbody>
        </table>
        <p class="small text-muted mb-0">«پیش‌فرض» یعنی کاربران جدید (حتی از طرف نمایندگان، API و ربات) روی همان نود ساخته شوند. کاربر هر زمان با دکمهٔ «انتقال» در ویرایش یا «انتقال همه» جابه‌جا می‌شود؛ مصرف و تاریخ‌ها حفظ می‌شود.</p>
    </div>
</div>

<div class="modal" tabindex="-1" id="node-modal">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="node-modal-title">افزودن نود</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="nd-id" value="">
                <div class="form-group mb-2"><label>نام</label><input class="form-control" id="nd-name" placeholder="مثلاً آلمان ۱"></div>
                <div class="form-group mb-2"><label>آدرس agent</label><input class="form-control" dir="ltr" id="nd-url" placeholder="https://1.2.3.4:8444"></div>
                <div class="form-group mb-2"><label>کلید API <span class="small text-muted" id="nd-key-hint"></span></label><input class="form-control" dir="ltr" id="nd-key" placeholder="کلیدی که نصب نود چاپ کرد"></div>
                <div class="form-group mb-2"><label>اثر انگشت گواهی (SHA-1)</label><input class="form-control" dir="ltr" id="nd-fp" placeholder="خالی = اولین اتصال را قبول کن"></div>
                <div class="form-group mb-2"><label>آدرس برای مشتری (دامنه یا IP)</label><input class="form-control" dir="ltr" id="nd-addr" placeholder="خالی = IP سرور"></div>
                <div class="row">
                    <div class="col-6"><label>پورت SSH مشتری</label><input class="form-control" inputmode="numeric" id="nd-ssh" value="22"></div>
                    <div class="col-6"><label>پورت UDPGW</label><input class="form-control" inputmode="numeric" id="nd-udp" value="7300"></div>
                </div>
            </div>
            <div class="modal-footer"><button class="btn btn-primary" id="nd-save" type="button">ذخیره</button></div>
        </div>
    </div>
</div>

<script>
$(function() {
    var base = baseUrl("ajax/nodes");
    function err(xhr) { return xhr.responseJSON && xhr.responseJSON.messages ? xhr.responseJSON.messages[0] : "خطا"; }
    function reset() { $("#nd-id").val(""); $("#nd-name,#nd-url,#nd-key,#nd-fp,#nd-addr").val(""); $("#nd-ssh").val("22"); $("#nd-udp").val("7300"); $("#nd-key-hint").text(""); }
    $("#btn-node-add").on("click", function() { reset(); $("#node-modal-title").text("افزودن نود"); $("#node-modal").modal("show"); });
    $(".btn-node-edit").on("click", function() {
        var d = $(this).data("node"); reset();
        $("#nd-id").val(d.id); $("#nd-name").val(d.name); $("#nd-url").val(d.api_url); $("#nd-fp").val(d.fingerprint);
        $("#nd-addr").val(d.address); $("#nd-ssh").val(d.ssh_port); $("#nd-udp").val(d.udp_port); $("#nd-key-hint").text("(خالی = بدون تغییر)");
        $("#node-modal-title").text("ویرایش نود"); $("#node-modal").modal("show");
    });
    $("#nd-save").on("click", function() {
        var id = $("#nd-id").val(), btn = $(this).prop("disabled", true);
        $.post(id ? base + "/" + id : base, {name: $("#nd-name").val(), api_url: $("#nd-url").val(), api_key: $("#nd-key").val(),
            fingerprint: $("#nd-fp").val(), address: $("#nd-addr").val(), ssh_port: $("#nd-ssh").val(), udp_port: $("#nd-udp").val()})
        .done(function() { location.reload(); })
        .fail(function(x) { btn.prop("disabled", false); alert(err(x)); });
    });
    function act(sel, path, confirmText) {
        $(sel).on("click", function() {
            var id = $(this).closest("tr").data("id");
            if (confirmText && !confirm(confirmText)) { return; }
            $.post(base + "/" + id + "/" + path).done(function() { location.reload(); }).fail(function(x) { alert(err(x)); });
        });
    }
    act(".btn-node-toggle", "toggle");
    act(".btn-node-default", "default");
    act(".btn-node-del", "delete", "این نود از پنل حذف شود؟ (سرور خودش دست‌نخورده می‌ماند)");
    $(".btn-node-test").on("click", function() {
        var id = $(this).closest("tr").data("id"), b = $(this).prop("disabled", true);
        $.post(base + "/" + id + "/test").done(function(r) {
            b.prop("disabled", false); var i = r.info || {};
            alert("وصل است ✔\nنسخه: " + (i.version || "-") + "\nهاست: " + (i.host || "-") + "\nپورت sshd: " + (i.sshd_port || "-") + "\nکاربران روی نود: " + (i.users || 0));
        }).fail(function(x) { b.prop("disabled", false); alert("وصل نشد: " + err(x)); });
    });
    $(".btn-node-moveall").on("click", function() {
        var from = $(this).data("id"), name = $(this).data("name");
        var to = prompt("همهٔ کاربرهای «" + name + "» به کدام سرور بروند؟ (۰ = مستر، یا شمارهٔ نود)\n" + <?= json_encode(implode("  |  ", array_map(function ($n) { return $n->id . " = " . $n->name; }, $nodes)), JSON_UNESCAPED_UNICODE) ?>, "0");
        if (to === null) { return; }
        to = parseInt(to, 10); if (isNaN(to) || to < 0) { alert("عدد معتبر وارد کنید"); return; }
        if (!confirm("انتقال همه شروع شود؟ ممکن است چند دقیقه طول بکشد؛ صفحه را نبندید.")) { return; }
        var b = $(this).prop("disabled", true);
        $.post(base + "/" + from + "/move-all", {to: to}).done(function(r) {
            alert(r.moved + " کاربر منتقل شد" + (r.failed ? "\n" + r.failed + " ناموفق: " + r.error : "")); location.reload();
        }).fail(function(x) { b.prop("disabled", false); alert(err(x)); });
    });
});
</script>
