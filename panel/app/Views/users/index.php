<style>
    .btn-items .btn-icon {
        width: 32px !important;
        height: 32px !important;
    }
    .btn-items .btn-icon .icon {
      font-size: 14px !important;
    }
</style>
<div class="custome-breadcrumb has-actions">
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= baseUrl("dashboard") ?>">داشبورد</a></li>
            <li class="breadcrumb-item"><a href="<?= baseUrl("users") ?>">کاربران</a></li>
            <li class="breadcrumb-item active">لیست</li>
        </ol>
    </nav>
    <div class="actions">
        <button class="btn btn-primary btn-ajax-views btn-float-icon" data-url="users/add">
            <?= inlineIcon("add", "icon") ?>
            کاربر تکی
        </button>
        <button class="btn btn-success btn-ajax-views btn-float-icon" data-url="users/bulk-add">
            <?= inlineIcon("add", "icon") ?>
            کاربر گروهی
        </button>
        <?php if (!empty($ownerList)) { ?>
        <select class="form-select d-inline-block w-auto" onchange="location.href='<?= baseUrl('users') ?>?owner='+encodeURIComponent(this.value)" title="فیلتر مالک">
            <option value="">همه مالک‌ها</option>
            <?php foreach ($ownerList as $o) { ?><option value="<?= htmlspecialchars($o) ?>" <?= $o === $ownerFilter ? 'selected' : '' ?>><?= htmlspecialchars($o) ?></option><?php } ?>
        </select>
        <?php } ?>
        <?php if (!empty($canFairUse)) { ?>
        <button class="btn btn-outline-primary btn-float-icon" id="btn-fair-use" type="button">
            <?= inlineIcon("clock", "icon") ?>
            محدودیت سرعت
        </button>
        <?php } ?>
        <button class="btn btn-outline-danger btn-float-icon" id="btn-purge-expired" type="button">
            <?= inlineIcon("trash", "icon") ?>
            حذف منقضی‌ها
        </button>
        <button class="btn btn-outline-danger btn-float-icon" id="btn-purge-never" type="button">
            <?= inlineIcon("trash", "icon") ?>
            حذف وصل‌نشده‌ها
        </button>
        <button class="btn btn-danger btn-float-icon" style="display: none;" id="btn-bulk-delete">
            <?= inlineIcon("trash", "icon") ?>
            حذف گروهی
        </button>
    </div>
</div>


<div class="card">
    <div class="card-header">
        <form id="filtering-form">
            <div class="row">
                <div class="col-lg-2">
                    <div class="form-group mb-1">
                        <label>جستجو</label>
                        <input type="search" name="main_search" class="form-control" placeholder="جستجو..." />
                    </div>
                </div>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label>وضعیت کاربران</label>
                        <select name="status" class="form-select">
                            <option value="">همه</option>
                            <option value="active">فعال</option>
                            <option value="de_active">غیر فعال</option>
                            <option value="expiry_date">انقضای تاریخ</option>
                            <option value="expiry_traffic">انقضای ترافیک</option>
                            <option value="never">هیچ‌وقت وصل نشده</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-danger mt-1 w-100" id="btn-delete-never-list" style="display:none">
                            حذف همین لیست (وصل‌نشده‌ها)
                        </button>
                    </div>
                </div>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label>تعداد کاربر</label>
                        <select name="limit_users" class="form-select">
                            <option value="">همه</option>
                            <option value="single">تک کاربری</option>
                            <option value="multi">چند کاربری</option>
                        </select>
                    </div>
                </div>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label> وضعیت اتصال</label>
                        <select name="conn_type" class="form-select">
                            <option value="">همه</option>
                            <option value="online">فقط آنلاین ها</option>
                            <option value="offline">فقط آفلاین ها</option>
                        </select>
                    </div>
                </div>
                <?php if (!empty($nodeList)) { ?>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label>سرور</label>
                        <select name="server" class="form-select">
                            <option value="">همه</option>
                            <option value="master">مستر</option>
                            <?php foreach ($nodeList as $nd) { ?><option value="<?= (int) $nd->id ?>"><?= htmlspecialchars($nd->name) ?></option><?php } ?>
                        </select>
                    </div>
                </div>
                <?php } ?>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label>محدودیت سرعت</label>
                        <select name="only_limited" class="form-select">
                            <option value="">همه</option>
                            <option value="1">فقط محدودشده‌ها</option>
                        </select>
                    </div>
                </div>
                <div class="col-6 col-lg-2">
                    <div class="form-group mb-1">
                        <label>مرتب‌سازی مصرف</label>
                        <select name="sort_usage" class="form-select">
                            <option value="">پیش‌فرض (جدیدترین)</option>
                            <option value="desc">از پرمصرف به کم‌مصرف</option>
                            <option value="asc">از کم‌مصرف به پرمصرف</option>
                        </select>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <div class="card-datatable table-responsive">
        <table id="users-table" class="table" style="width: 100%;">
            <tbody>

            </tbody>
        </table>
    </div>
</div>


<?php if (!empty($canFairUse)) { ?>
<div class="modal" tabindex="-1" id="fair-use-modal">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">محدودیت سرعت پلکانی</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2">
                    وقتی روشن باشد، هر کاربری که مصرفِ <b>همین ماهِ سرویسش</b> از یک پله بگذرد با سرعت همان پله محدود می‌شود؛ هرچه بیشتر مصرف کند سرعت کمتر.
                    ماه از تاریخ شروع سرویس حساب می‌شود و <b>هر ۳۰ روز مصرف از صفر شروع می‌شود</b> (پلن ۲ و ۳ ماهه هم هر ماه ریست می‌شود).
                    <b>فقط سرویس‌های حجم نامحدود</b> محدود می‌شوند؛ سرویس‌های حجمی هیچ محدودیتی نمی‌گیرند.
                    خاموش = هیچ‌کس محدود نیست. هر دقیقه چند بار بررسی می‌شود.
                </p>
                <p class="small mb-2" id="fu-stats"></p>
                <div class="alert alert-warning py-1 small mb-2" id="fu-warn" style="display:none"></div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="fu-enabled">
                    <label class="form-check-label" for="fu-enabled">فعال (برای سرویس‌های نامحدود)</label>
                </div>
                <label class="mb-1">پله‌ها: بعد از این حجم (گیگ) ← این سرعت (مگابیت بر ثانیه)</label>
                <div id="fu-tiers"></div>
                <button type="button" class="btn btn-sm btn-outline-secondary mt-1" id="fu-add">+ افزودن پله</button>
                <div class="form-text">مثال: ۷۰ گیگ ← ۳ ، ۱۰۰ گیگ ← ۲ ، ۱۳۰ گیگ ← ۱٫۵ (حداکثر ۶ پله، اعشار مجاز، حداقل ۰٫۵). سرعت برای هر اتصال (هر دستگاه) و در هر دو جهت است.</div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-primary" id="fu-save" type="button">ذخیره</button>
            </div>
        </div>
    </div>
</div>
<script>
    $(function() {
        var fuUrl = baseUrl("ajax/users/fair-use");
        function fuRow(gb, mbit) {
            var r = $('<div class="d-flex gap-2 align-items-center mb-1 fu-tier"></div>');
            r.append($('<input class="form-control" inputmode="decimal" data-gb placeholder="گیگ">').val(gb));
            r.append('<span>←</span>');
            r.append($('<input class="form-control" inputmode="decimal" data-mbit placeholder="Mbit/s">').val(mbit));
            r.append($('<button type="button" class="btn btn-sm btn-outline-danger">×</button>').on("click", function() {
                if ($("#fu-tiers .fu-tier").length > 1) { r.remove(); }
            }));
            $("#fu-tiers").append(r);
        }
        $("#fu-add").on("click", function() {
            if ($("#fu-tiers .fu-tier").length < 6) { fuRow("", ""); }
        });
        $("#btn-fair-use").on("click", function() {
            $.getJSON(fuUrl).done(function(d) {
                var s = d.settings || {};
                $("#fu-enabled").prop("checked", !!s.enabled);
                $("#fu-tiers").empty();
                $.each(s.tiers || [], function(i, t) { fuRow(t.gb, t.mbit); });
                $("#fu-stats").text(d.limited_now + " کاربر محدود هستند (" + d.limited_online + " نفرشان همین الان وصل‌اند)");
                var w = [];
                if (d.calc_traffic === false) { w.push("محاسبهٔ ترافیک در تنظیمات خاموش است؛ بدون آن محدودیت کار نمی‌کند."); }
                if (d.error) { w.push(d.error); }
                $("#fu-warn").text(w.join(" ")).toggle(w.length > 0);
                $("#fair-use-modal").modal("show");
            }).fail(function() { alert("خطا در دریافت تنظیمات"); });
        });
        $("#fu-save").on("click", function() {
            var tiers = [];
            $("#fu-tiers .fu-tier").each(function() {
                var g = $(this).find("[data-gb]").val(), m = $(this).find("[data-mbit]").val();
                if (g !== "" || m !== "") { tiers.push({gb: g, mbit: m}); }
            });
            var btn = $(this).prop("disabled", true);
            $.post(fuUrl, {enabled: $("#fu-enabled").is(":checked") ? 1 : 0, tiers: tiers}).done(function(r) {
                btn.prop("disabled", false);
                $("#fair-use-modal").modal("hide");
                alert($("#fu-enabled").is(":checked") ? "محدودیت سرعت روشن شد؛ تا چند ثانیه اعمال می‌شود." : "محدودیت سرعت خاموش شد؛ تا چند ثانیه برداشته می‌شود.");
            }).fail(function(xhr) {
                btn.prop("disabled", false);
                var m = xhr.responseJSON && xhr.responseJSON.messages ? xhr.responseJSON.messages[0] : "خطا در ذخیره";
                alert(m);
            });
        });
    });
</script>
<?php } ?>

<div class="modal" tabindex="-1" id="renewal-users-modal">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">تمدید کاربر</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="renewal-users-form" method="put">
                    <div class="form-group">
                        <label>تعداد روزهای تمدید</label>
                        <input type="number" name="renewal_days" class="form-control" min="1" placeholder="تعداد روزهای تمدید را وارد کنید" required>
                    </div>
                    <div class="row">
                        <div class="col-lg-6">
                            <div class="form-group">
                                <label>ثبت از امروز</label>
                                <div class="form-control">
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" name="renewal_date" value="yes" required>
                                        <label class="form-check-label  mb-0">بلی</label>
                                    </div>
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" checked name="renewal_date" value="no" required>
                                        <label class="form-check-label  mb-0">خیر</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <div class="form-group">
                                <label>ریست کردن ترافیک</label>
                                <div class="form-control">
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" name="renewal_traffic" value="yes" required>
                                        <label class="form-check-label  mb-0">بلی</label>
                                    </div>
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" checked name="renewal_traffic" value="no" required>
                                        <label class="form-check-label  mb-0">خیر</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn btn-primary" id="btn-submit-renewal" form='renewal-users-form'>
                    <?= inlineIcon("save") ?>
                    ذخیره
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    var activeStatus = "<?= $activeStatus ?>";
    var tablePageLength = 25;
</script>
<script>
    $(function() {
        // "never connected" filter: show the delete-this-list button
        $("select[name=status]").on("change", function() {
            $("#btn-delete-never-list").toggle($(this).val() === "never");
        }).trigger("change");
        $("#btn-delete-never-list").on("click", function() {
            var btn = $(this).prop("disabled", true);
            var url = baseUrl("ajax/users/purge-expired");
            $.post(url, {dry: 1, never: 1, older_days: 0}).done(function(r) {
                btn.prop("disabled", false);
                if (!r.count) { alert("اکانت وصل‌نشده‌ای وجود ندارد."); return; }
                if (!confirm(r.count + " اکانتِ این لیست (هیچ‌وقت وصل نشده و حجمی مصرف نکرده) برای همیشه از پنل و سرور حذف می‌شوند و قابل بازگشت نیست. ادامه می‌دهید؟")) { return; }
                btn.prop("disabled", true);
                $.post(url, {never: 1, older_days: 0}).done(function(x) {
                    alert(x.count + " اکانت حذف شد.");
                    location.reload();
                }).fail(function(xhr) {
                    var m = xhr.responseJSON && xhr.responseJSON.messages ? xhr.responseJSON.messages[0] : "خطا";
                    alert(m); btn.prop("disabled", false);
                });
            }).fail(function() { btn.prop("disabled", false); alert("خطا در ارتباط با پنل"); });
        });
        $("#btn-purge-never").on("click", function() {
            var days = prompt("اکانت‌هایی که هیچ‌وقت وصل نشده‌اند و حجمی مصرف نکرده‌اند و حداقل چند روز از ساختشان گذشته حذف شوند؟ (عدد؛ ۰ یعنی همه)", "7");
            if (days === null) { return; }
            days = parseInt(days, 10);
            if (isNaN(days) || days < 0) { alert("عدد معتبر وارد کنید."); return; }
            var btn = $(this).prop("disabled", true);
            var url = baseUrl("ajax/users/purge-expired");
            $.post(url, {dry: 1, never: 1, older_days: days}).done(function(r) {
                btn.prop("disabled", false);
                if (!r.count) { alert("اکانت وصل‌نشده‌ای با این شرط وجود ندارد."); return; }
                if (!confirm(r.count + " اکانت که هیچ‌وقت وصل نشده‌اند برای همیشه از پنل و سرور حذف می‌شوند و قابل بازگشت نیست. ادامه می‌دهید؟")) { return; }
                btn.prop("disabled", true);
                $.post(url, {never: 1, older_days: days}).done(function(x) {
                    alert(x.count + " اکانت حذف شد.");
                    location.reload();
                }).fail(function(xhr) {
                    var m = xhr.responseJSON && xhr.responseJSON.messages ? xhr.responseJSON.messages[0] : "خطا";
                    alert(m); btn.prop("disabled", false);
                });
            }).fail(function() { btn.prop("disabled", false); alert("خطا در ارتباط با پنل"); });
        });
        $("#btn-purge-expired").on("click", function() {
            var btn = $(this).prop("disabled", true);
            var url = baseUrl("ajax/users/purge-expired");
            $.post(url, {dry: 1}).done(function(r) {
                btn.prop("disabled", false);
                if (!r.count) { alert("اکانت منقضی‌شده‌ای وجود ندارد."); return; }
                if (!confirm(r.count + " اکانت منقضی (تاریخ یا حجم) برای همیشه از پنل و سرور حذف می‌شود. ادامه می‌دهید؟")) { return; }
                btn.prop("disabled", true);
                $.post(url, {}).done(function(x) {
                    alert(x.count + " اکانت منقضی حذف شد.");
                    location.reload();
                }).fail(function(xhr) {
                    var m = xhr.responseJSON && xhr.responseJSON.messages ? xhr.responseJSON.messages[0] : "خطا";
                    alert(m); btn.prop("disabled", false);
                });
            }).fail(function() { btn.prop("disabled", false); alert("خطا در ارتباط با پنل"); });
        });
    });
</script>
