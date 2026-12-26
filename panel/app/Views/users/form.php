<?php
$userValues         = isset($userValues) ? $userValues : null;
$userId             = getArrayValue($userValues, "id");
$username           = getArrayValue($userValues, "username");
$password           = getArrayValue($userValues, "password");
$email              = getArrayValue($userValues, "email");
$mobile             = getArrayValue($userValues, "mobile");
$desc               = getArrayValue($userValues, "desc");
$traffic            = getArrayValue($userValues, "traffic");
$startDate          = getArrayValue($userValues, "start_date");
$endDate            = getArrayValue($userValues, "end_date");
$expiryDays         = getArrayValue($userValues, "expiry_days");
$expiryType         = getArrayValue($userValues, "expiry_type");
$concurrentUsers    = getArrayValue($userValues, "limit_users");
$endDateJD          = getArrayValue($userValues, "end_date_jd"); //jalali date
$startDateJD        = getArrayValue($userValues, "start_date_jd"); //jalali date


$formMethod = $userId ? "put" : "post";
$formAction = $userId ? baseUrl("ajax/users/$userId") : baseUrl("ajax/users");
$expiryType = !$userId ? "days" : (!$startDate ? "days" : "date");

$detailsUrl = "users/$userId/info";
if ($traffic) {
    $traffic  = trafficToGB($traffic);
}
?>

<?php
$agMe    = (getAdminRole() != "admin") ? \App\Agency\Agency::me() : null;
$agPlans = ($agMe && !$userId) ? \App\Agency\Agency::plansFor($agMe) : [];
?>
<div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
        <div class="modal-header">
            <h5 class="modal-title">
                <?php if (!empty($refrence)) { ?>
                    <?php if ($refrence == "details") { ?>
                        <button type="button" class="btn btn-secondary rounded-circle btn-icon btn-ajax-views" data-url="<?= $detailsUrl ?>">
                            <?= inlineIcon("arrow-right") ?>
                        </button>
                    <?php } ?>
                <?php } ?>
                <?= $userId  ? "ویرایش کاربر" : "افزودن کاربر" ?>

            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
            <form id="user-form" method="<?= $formMethod ?>" action="<?= $formAction ?>">
                <?php if (!$agMe && getAdminRole() == "admin" && \App\Libraries\Nodes::ensureSchema() && \App\Libraries\Nodes::has()) {
                    $curNode = (int) getArrayValue($userValues, "node_id");
                ?>
                    <?php if (!$userId) { ?>
                    <div class="form-group mb-2">
                        <label class="form-label">سرور (نود)</label>
                        <select name="node_id" class="form-select">
                            <option value="">پیش‌فرض پنل</option>
                            <option value="0">مستر (همین سرور)</option>
                            <?php foreach (\App\Libraries\Nodes::all() as $nd) { if ((int) $nd->enabled !== 1) { continue; } ?>
                                <option value="<?= (int) $nd->id ?>"><?= htmlspecialchars($nd->name) ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <?php } else { ?>
                    <div class="form-group mb-2">
                        <label class="form-label">سرور فعلی: <b><?= $curNode ? htmlspecialchars(\App\Libraries\Nodes::label($curNode)) : "مستر" ?></b></label>
                        <div class="input-group">
                            <select id="move-node-id" class="form-select">
                                <option value="0" <?= $curNode ? "" : "disabled" ?>>مستر (همین سرور)</option>
                                <?php foreach (\App\Libraries\Nodes::all() as $nd) { if ((int) $nd->enabled !== 1 || (int) $nd->id === $curNode) { continue; } ?>
                                    <option value="<?= (int) $nd->id ?>"><?= htmlspecialchars($nd->name) ?></option>
                                <?php } ?>
                            </select>
                            <button type="button" class="btn btn-outline-primary" id="btn-move-user" data-id="<?= (int) $userId ?>">انتقال</button>
                        </div>
                        <div class="form-text">کاربر با مصرف و تاریخ‌هایش به آن سرور می‌رود؛ اتصال‌های فعلی قطع می‌شود و لینک اتصال عوض می‌شود.</div>
                    </div>
                    <script>
                        $("#btn-move-user").on("click", function() {
                            var b = $(this), to = $("#move-node-id").val();
                            if (!confirm("کاربر منتقل شود؟")) { return; }
                            b.prop("disabled", true);
                            $.post(baseUrl("ajax/users/" + b.data("id") + "/move"), {node_id: to}).done(function() {
                                alert("منتقل شد"); location.reload();
                            }).fail(function(x) {
                                b.prop("disabled", false);
                                alert(x.responseJSON && x.responseJSON.messages ? x.responseJSON.messages[0] : "خطا");
                            });
                        });
                    </script>
                    <?php } ?>
                <?php } ?>
                <?php if ($agMe && !$userId) { ?>
                    <div class="form-group mb-2">
                        <?php if ($agPlans) { ?>
                            <label class="form-label">پلن</label>
                            <select name="plan_id" id="ag-plan" class="form-select">
                                <option value="">انتخاب دستی</option>
                                <?php foreach ($agPlans as $pl) { ?>
                                    <option value="<?= (int) $pl['id'] ?>" data-days="<?= (int) $pl['days'] ?>" data-devices="<?= (int) $pl['devices'] ?>"><?= htmlspecialchars($pl['name']) ?> — <?= (int) $pl['days'] ?> روز</option>
                                <?php } ?>
                            </select>
                        <?php } ?>
                        <div class="form-text text-info" id="ag-quote"></div>
                    </div>
                <?php } ?>
                <div class="row">
                    <div class="col-lg-6">
                        <div class="form-group mb-2">
                            <label for="username" class="form-label">نام کاربری (فقط حروف انگلیسی و اعداد)</label>
                            <input type="text" value="<?= $username ?>" name="username" autocomplete="off" class="form-control" placeholder="نام کاربری را وارد کنید" required>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group mb-2">
                            <label for="password" class="form-label">رمز عبور</label>
                            <div class="input-group">
                                <input type="text" value="<?= $password ?>" name="password" class="form-control" placeholder="رمز عبور را وارد کنید" required>
                                <button class="btn btn-outline-primary" type="button" id="btn-generate-pass">
                                    <?= inlineIcon("key") ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-6">
                        <div class="form-group mb-2">
                            <label for="username" class="form-label">ایمیل</label>
                            <input type="email" value="<?= $email ?>" name="email" class="form-control text-end dir-ltr" dir="ltr" placeholder="example@example.com">
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group mb-2">
                            <label for="mobile" class="form-label">شماره تلفن</label>
                            <input type="text" value="<?= $mobile ?>" name="mobile" class="form-control" placeholder="شماره تلفن کاربر را وارد کنید">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-lg-6">

                        <div class="form-group mb-2">
                            <label for="limit_users" class="form-label">تعداد کاربران همزمان</label>
                            <input type="number" min="1" value="<?= $concurrentUsers ?>" name="limit_users" class="form-control" placeholder="تعداد کاربر را وارد کنید" required>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-group mb-2">
                            <label fotn class="form-label">مقدار ترافیک (0 نامحدود)</label>
                            <div class="input-group">
                                <input type="number" value="<?= $traffic ?>" name="traffic" min="0" class="form-control" placeholder="مقدار ترافیک قابل مصرف را وارد کنید" required>
                                <span class="input-group-text">گیگابایت</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="row">

                    <?php if (!$startDate) { ?>
                        <div class="col-lg-12 mb-2">
                            <div class="form-group mb-3">
                                <label for="expiry_type" class="form-label">زمان انقضاء</label>
                                <div class="form-control">
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" name="expiry_type" value="days" required <?= $expiryType == "days" ? "checked" : "" ?>>
                                        <label class="form-check-label  mb-0"> براساس روز (از اولین اتصال)</label>
                                    </div>
                                    <div class="form-check form-check-inline mb-0">
                                        <input class="form-check-input" type="radio" name="expiry_type" value="date" required <?= $expiryType == "date" ? "checked" : "" ?>>
                                        <label class="form-check-label  mb-0">بر اساس تاریخ</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php } ?>

                    <div class="col-lg-12 mb-2" id="expiry-by-days" style="display: <?= $expiryType == "days" ? "block" : "none" ?>;">
                        <div class="mb-2">
                            <div class="form-group mb-0">
                                <label for="exp_days" class="form-label">زمان انقضاء (از اولین اتصال)</label>
                                <div class="input-group">
                                    <input type="number" min="1" name="exp_days" value="<?= $expiryDays ?>" class="form-control" placeholder="تعداد روز" required>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if ($startDateJD) { ?>
                        <div class="form-group  mb-2">
                            <label class="form-label">تاریخ شروع</label>
                            <input type="text" disabled class="form-control" value="<?= $startDateJD ?>">
                        </div>
                    <?php } ?>
                    <div class="col-lg-12 mb-2" id="expiry-by-date" style="display: <?= $expiryType == "date" ? "block" : "none" ?>">
                        <div class="form-group mb-0">
                            <label for="exp_date" class="form-label">تاریخ انقضاء</label>
                            <input type="text" class="form-control datepicker" name="exp_date" value="<?= $endDateJD ?>" placeholder="تاریخ را انتخاب کنید" required>
                        </div>
                    </div>
                </div>
                <div class="form-group mb-2">
                    <label fotn class="form-label">توضیحات</label>
                    <textarea name="desc" class="form-control" placeholder="متن توضیحات را وارد کنید"><?= $desc ?></textarea>
                </div>
            </form>
        </div>
        <div class="modal-footer">
            <button class="btn btn-primary btn-float-icon" id="btn-submit-user" form='user-form'>
                <?= inlineIcon("save") ?>
                <?= $userId ? " ویرایش کاربر" : " افزودن کاربر" ?>
            </button>
        </div>
    </div>
</div>

<script>
    var formMode = "<?= !$userId ? "add" : "edit" ?>";
    window.initUsersForm(formMode);
</script>
<?php if ($agMe && !$userId) { ?>
<script>
    (function() {
        var $f = $("#user-form"), timer = null;
        function quote() {
            var t = $f.find("[name=expiry_type]:checked").val();
            $.post(baseUrl("agency/my/quote"), {
                type: "create", plan_id: $("#ag-plan").val() || 0,
                days: $f.find("[name=exp_days]").val() || 0, gb: $f.find("[name=traffic]").val() || 0,
                devices: $f.find("[name=limit_users]").val() || 1
            }).done(function(r) { $("#ag-quote").text(r.text || ""); })
              .fail(function(x) { $("#ag-quote").text(x.responseJSON && x.responseJSON.messages ? x.responseJSON.messages[0] : ""); });
        }
        function later() { clearTimeout(timer); timer = setTimeout(quote, 300); }
        $("#ag-plan").on("change", function() {
            var o = $(this).find(":selected");
            if (o.val()) {
                $f.find("[name=expiry_type][value=days]").prop("checked", true).trigger("change");
                $f.find("[name=exp_days]").val(o.data("days"));
                $f.find("[name=limit_users]").val(o.data("devices"));
            }
            later();
        });
        $f.on("input change", "[name=exp_days],[name=limit_users],[name=traffic]", later);
        later();
    })();
</script>
<?php } ?>
