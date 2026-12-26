<?php

namespace App\Controllers;

use App\Libraries\Nodes as N;

/** Nodes page (managers only): other servers that hold accounts for this panel */
class Nodes extends BaseController
{
    public function __construct()
    {
        $this->data["activeMenu"] = "nodes";
        parent::__construct($this);
    }

    private function fail($response, $message, $status = 400)
    {
        return $response->withStatus($status)->withJson(["status" => "error", "messages" => [$message]]);
    }

    private function admin($response)
    {
        $me = \App\Agency\Agency::me();
        if (getAdminRole() !== "admin" || ($me && !\App\Agency\Agency::isAdmin($me))) {
            return $this->fail($response, "دسترسی ندارید", 403);
        }
        return null;
    }

    public function index($request, $response, $args)
    {
        N::ensureSchema();
        $counts = [];
        try {
            foreach (db('users')->whereNotNull('node_id')->selectRaw('node_id, COUNT(*) as c')->groupBy('node_id')->get() as $r) {
                $counts[(int) $r->node_id] = (int) $r->c;
            }
            $masterCount = (int) db('users')->where(function ($q) {
                $q->whereNull('node_id')->orWhere('node_id', 0);
            })->count();
        } catch (\Throwable $e) {
            $masterCount = 0;
        }
        $viewData = [];
        $viewData["pageTitle"]    = "نودها (سرورهای کاربران)";
        $viewData["viewContent"]  = "nodes/index.php";
        $viewData["activeMenu"]   = "nodes";
        $viewData["activePage"]   = "nodes";
        $viewData["nodes"]        = N::all();
        $viewData["health"]       = N::health();
        $viewData["counts"]       = $counts;
        $viewData["masterCount"]  = $masterCount;
        $this->render($viewData);
    }

    /** fields of the add / edit form */
    private function fields($pdata, $keepKey = null)
    {
        $name = trim((string) (isset($pdata["name"]) ? $pdata["name"] : ""));
        $url  = rtrim(trim((string) (isset($pdata["api_url"]) ? $pdata["api_url"] : "")), "/");
        $key  = trim((string) (isset($pdata["api_key"]) ? $pdata["api_key"] : ""));
        $addr = trim((string) (isset($pdata["address"]) ? $pdata["address"] : ""));
        $fp   = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string) (isset($pdata["fingerprint"]) ? $pdata["fingerprint"] : "")));
        if ($name === "" || !preg_match('/^[\p{L}0-9 _.\-]{1,64}$/u', $name)) {
            throw new \RuntimeException("نام نود معتبر نیست (حروف، عدد، فاصله و - _ .)");
        }
        if (!preg_match('~^https://[A-Za-z0-9.\-\[\]:]+(:\d{1,5})?$~', $url)) {
            throw new \RuntimeException("آدرس agent باید مثل https://1.2.3.4:8444 باشد");
        }
        if ($key === "" && $keepKey !== null) {
            $key = $keepKey;
        }
        if (strlen($key) < 16 || !preg_match('/^[A-Za-z0-9_\-]+$/', $key)) {
            throw new \RuntimeException("کلید API معتبر نیست");
        }
        if ($addr !== "" && !preg_match('/^[A-Za-z0-9.\-]{1,190}$/', $addr)) {
            throw new \RuntimeException("آدرس برای مشتری فقط دامنه یا IP باشد");
        }
        if ($fp !== "" && strlen($fp) !== 40) {
            throw new \RuntimeException("اثر انگشت (SHA-1) باید ۴۰ حرف هگز باشد");
        }
        $ssh = (int) (isset($pdata["ssh_port"]) ? $pdata["ssh_port"] : 22);
        $udp = (int) (isset($pdata["udp_port"]) ? $pdata["udp_port"] : 7300);
        if ($ssh < 1 || $ssh > 65535 || $udp < 1 || $udp > 65535) {
            throw new \RuntimeException("پورت معتبر نیست");
        }
        return ["name" => $name, "api_url" => $url, "api_key" => $key, "address" => $addr, "fingerprint" => $fp, "ssh_port" => $ssh, "udp_port" => $udp];
    }

    public function ajaxSave($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        N::ensureSchema();
        $pdata = (array) $request->getParsedBody();
        $id    = isset($args["id"]) ? (int) $args["id"] : 0;
        try {
            $cur = $id ? db('nodes')->where('id', $id)->first() : null;
            if ($id && !$cur) {
                return $this->fail($response, "نود یافت نشد", 404);
            }
            $f = $this->fields($pdata, $cur ? $cur->api_key : null);
            if (db('nodes')->where('name', $f["name"])->where('id', '!=', $id)->exists()) {
                return $this->fail($response, "این نام قبلاً استفاده شده");
            }
            // it must answer before it is saved
            list($ok, $health, $err) = N::call((object) $f, "GET", "/api/health", null, 8);
            if (!$ok) {
                return $this->fail($response, "به agent وصل نشد: " . $err);
            }
            if ($f["fingerprint"] === "" && !empty($health["fp"])) {
                $f["fingerprint"] = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string) $health["fp"]));
            }
            if ($f["address"] === "") {
                $f["address"] = (string) parse_url($f["api_url"], PHP_URL_HOST);
            }
            if ($id) {
                db('nodes')->where('id', $id)->update($f);
            } else {
                $f["ctime"] = time();
                $f["enabled"] = 1;
                $f["is_default"] = 0;
                db('nodes')->insert($f);
            }
        } catch (\RuntimeException $e) {
            return $this->fail($response, $e->getMessage());
        } catch (\Throwable $e) {
            @error_log("node save: " . $e->getMessage());
            return $this->fail($response, "ذخیره نشد");
        }
        N::forget();
        return $response->withStatus(200)->withJson(["status" => "success"]);
    }

    public function ajaxToggle($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        $id  = (int) $args["id"];
        $row = db('nodes')->where('id', $id)->first();
        if (!$row) {
            return $this->fail($response, "نود یافت نشد", 404);
        }
        $new = (int) $row->enabled === 1 ? 0 : 1;
        db('nodes')->where('id', $id)->update(["enabled" => $new] + ($new === 0 ? ["is_default" => 0] : []));
        N::forget();
        return $response->withStatus(200)->withJson(["status" => "success", "enabled" => $new]);
    }

    /** new accounts (also from resellers, the API and the bot) go to this node; clicking again goes back to this server */
    public function ajaxDefault($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        $id  = (int) $args["id"];
        $row = db('nodes')->where('id', $id)->first();
        if (!$row) {
            return $this->fail($response, "نود یافت نشد", 404);
        }
        $was = (int) $row->is_default === 1;
        db('nodes')->update(["is_default" => 0]);
        if (!$was) {
            if ((int) $row->enabled !== 1) {
                return $this->fail($response, "نود غیرفعال است");
            }
            db('nodes')->where('id', $id)->update(["is_default" => 1]);
        }
        N::forget();
        return $response->withStatus(200)->withJson(["status" => "success", "is_default" => $was ? 0 : 1]);
    }

    public function ajaxTest($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        $n = N::find((int) $args["id"]);
        if (!$n) {
            return $this->fail($response, "نود یافت نشد", 404);
        }
        list($ok, $d, $err) = N::call($n, "GET", "/api/health", null, 8);
        if (!$ok) {
            return $this->fail($response, $err);
        }
        return $response->withStatus(200)->withJson(["status" => "success", "info" => $d]);
    }

    public function ajaxDelete($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        $id = (int) $args["id"];
        if (db('users')->where('node_id', $id)->exists()) {
            return $this->fail($response, "این نود هنوز کاربر دارد؛ اول کاربرها را به سرور دیگری ببرید.");
        }
        db('nodes')->where('id', $id)->delete();
        N::forget();
        return $response->withStatus(200)->withJson(["status" => "success"]);
    }

    /** every account of one server moved to another (0 = this server); can take a while */
    public function ajaxMoveAll($request, $response, $args)
    {
        if ($deny = $this->admin($response)) {
            return $deny;
        }
        $pdata = (array) $request->getParsedBody();
        $from  = (int) $args["id"];
        $to    = isset($pdata["to"]) ? (int) $pdata["to"] : 0;
        if ($from === $to) {
            return $this->fail($response, "مبدأ و مقصد یکی است");
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $q = db('users');
        $from > 0 ? $q->where('node_id', $from) : $q->where(function ($w) {
            $w->whereNull('node_id')->orWhere('node_id', 0);
        });
        $moved = 0;
        $failed = 0;
        $first  = "";
        foreach ($q->limit(2000)->get() as $row) {
            try {
                N::moveUser($row, $to);
                $moved++;
            } catch (\Throwable $e) {
                $failed++;
                if ($first === "") {
                    $first = $e->getMessage();
                }
                if ($failed >= 5 && $moved === 0) {
                    break;          // the target is not answering
                }
            }
        }
        return $response->withStatus(200)->withJson(["status" => "success", "moved" => $moved, "failed" => $failed, "error" => $first]);
    }
}
