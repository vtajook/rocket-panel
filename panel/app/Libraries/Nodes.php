<?php

namespace App\Libraries;

use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Nodes: other servers that hold SSH accounts for this panel (the "master").
 *
 *  - The master keeps the database: accounts, dates, limits, the traffic totals.
 *  - A node runs a small agent (node/rocket_node_agent.py). The account itself lives on the node
 *    (server user, sshd, udpgw), and the node counts each account's traffic and who is online.
 *  - The master asks every node a few seconds for the numbers and adds them to the same tables,
 *    so reports, limits, expiry and the account pages work for node accounts like for local ones.
 *  - An account can be moved between the master and any node (users.node_id; NULL / 0 = master).
 *
 * Talks to the agent over HTTPS with an API key; the agent's self-signed certificate is pinned by
 * its SHA-1 fingerprint (shown by the node installer).
 */
class Nodes
{
    const SCHEMA_VERSION = 1;
    const STALE_SECS     = 40;       // node numbers older than this are not shown as online

    private static $ready = null;
    private static $nodes = null;
    private static $hint  = [];

    private static function file($name)
    {
        return PATH_STORAGE . DS . $name;
    }

    private static function readJson($name)
    {
        $raw = is_file(self::file($name)) ? @file_get_contents(self::file($name)) : '';
        $d   = $raw ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    private static function writeJson($name, $data)
    {
        $tmp = self::file($name) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
            @rename($tmp, self::file($name));
        }
    }

    // ------------------------------------------------------------------ schema

    /** creates the nodes table and users.node_id once (idempotent; a marker file keeps normal requests cheap) */
    public static function ensureSchema()
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        $marker = self::file("nodes_schema.ver");
        if (@file_get_contents($marker) === (string) self::SCHEMA_VERSION) {
            return self::$ready = true;
        }
        try {
            db();
            $schema = Capsule::schema();
            if (!$schema->hasTable('nodes')) {
                $schema->create('nodes', function ($t) {
                    $t->increments('id');
                    $t->string('name', 64)->unique();
                    $t->string('address', 190)->default('');       // host shown to customers in their links
                    $t->string('api_url', 255)->default('');       // https://IP:PORT of the agent
                    $t->string('api_key', 128)->default('');
                    $t->string('fingerprint', 64)->default('');    // SHA-1 of the agent certificate
                    $t->integer('ssh_port')->default(22);           // port customers connect to
                    $t->integer('udp_port')->default(7300);
                    $t->tinyInteger('enabled')->default(1);
                    $t->tinyInteger('is_default')->default(0);      // new accounts are created here
                    $t->integer('ctime')->default(0);
                    $t->integer('last_seen')->default(0);
                    $t->string('last_error', 255)->default('');
                    $t->text('info')->nullable();
                });
            }
            if (!$schema->hasColumn('users', 'node_id')) {
                $schema->table('users', function ($t) {
                    $t->integer('node_id')->nullable()->default(null);
                });
            }
            @file_put_contents($marker, (string) self::SCHEMA_VERSION);
            return self::$ready = true;
        } catch (\Throwable $e) {
            @error_log("nodes schema: " . $e->getMessage());
            return self::$ready = false;
        }
    }

    // ------------------------------------------------------------------ rows

    /** all nodes, keyed by id */
    public static function all()
    {
        if (self::$nodes === null) {
            self::$nodes = [];
            if (self::ensureSchema()) {
                try {
                    foreach (db('nodes')->orderBy('id')->get() as $n) {
                        self::$nodes[(int) $n->id] = $n;
                    }
                } catch (\Throwable $e) {
                    @error_log("nodes: " . $e->getMessage());
                }
            }
        }
        return self::$nodes;
    }

    public static function forget()
    {
        self::$nodes = null;
    }

    public static function find($id)
    {
        $all = self::all();
        return isset($all[(int) $id]) ? $all[(int) $id] : null;
    }

    public static function has()
    {
        return count(self::all()) > 0;
    }

    /** the node new accounts go to (0 = this server) */
    public static function defaultNodeId()
    {
        foreach (self::all() as $n) {
            if ((int) $n->is_default === 1 && (int) $n->enabled === 1) {
                return (int) $n->id;
            }
        }
        return 0;
    }

    /** remember which node an account lives on (call before its database row is deleted) */
    public static function hint($username, $nodeId)
    {
        self::$hint[(string) $username] = (int) $nodeId;
    }

    /** the node this account lives on, or null for the master */
    public static function nodeFor($username)
    {
        $username = (string) $username;
        if (!self::ensureSchema()) {
            return null;
        }
        if (!isset(self::$hint[$username])) {
            try {
                self::$hint[$username] = (int) db('users')->where('username', $username)->value('node_id');
            } catch (\Throwable $e) {
                return null;
            }
        }
        $id = self::$hint[$username];
        return $id > 0 ? self::find($id) : null;
    }

    /** name shown for an account's server ("" = master) */
    public static function label($nodeId)
    {
        $n = (int) $nodeId > 0 ? self::find($nodeId) : null;
        return $n ? $n->name : "";
    }

    /** host / ports a customer of this account connects to */
    public static function connectInfo($nodeId)
    {
        $n = (int) $nodeId > 0 ? self::find($nodeId) : null;
        if (!$n) {
            return null;
        }
        return [
            "host" => $n->address !== "" ? $n->address : (string) parse_url($n->api_url, PHP_URL_HOST),
            "ssh"  => (int) $n->ssh_port,
            "udp"  => (int) $n->udp_port,
        ];
    }

    // ------------------------------------------------------------------ http to the agent

    /** [ok, data, error] */
    public static function call($node, $method, $path, $payload = null, $timeout = 6)
    {
        $url = rtrim((string) $node->api_url, "/") . $path;
        if (stripos($url, "https://") !== 0) {
            return [false, null, "آدرس agent باید با https:// شروع شود"];
        }
        $headers = "X-Api-Key: " . $node->api_key . "\r\nAccept: application/json\r\n";
        $http = ["method" => $method, "timeout" => $timeout, "ignore_errors" => true, "header" => $headers];
        if ($payload !== null) {
            $http["content"] = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $http["header"] .= "Content-Type: application/json\r\n";
        }
        $ssl = ["verify_peer" => false, "verify_peer_name" => false, "allow_self_signed" => true];
        $fp  = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string) $node->fingerprint));
        if (strlen($fp) === 40 || strlen($fp) === 32) {
            $ssl["peer_fingerprint"] = $fp;
        }
        $ctx  = stream_context_create(["http" => $http, "ssl" => $ssl]);
        $raw  = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            $e = error_get_last();
            return [false, null, $e && !empty($e["message"]) ? substr(preg_replace('/^.*?:\s*/', '', $e["message"]), 0, 180) : "no answer"];
        }
        $code = 0;
        if (!empty($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        $data = json_decode($raw, true);
        if ($code === 401 || $code === 403) {
            return [false, null, "کلید API اشتباه است"];
        }
        if ($code < 200 || $code >= 300) {
            $msg = is_array($data) && !empty($data["error"]) ? (string) $data["error"] : ("HTTP " . $code);
            return [false, is_array($data) ? $data : null, $msg];
        }
        return [true, is_array($data) ? $data : [], ""];
    }

    private static function must($node, $method, $path, $payload, $timeout = 25)
    {
        list($ok, $data, $err) = self::call($node, $method, $path, $payload, $timeout);
        if (!$ok) {
            throw new \RuntimeException("نود «" . $node->name . "»: " . $err);
        }
        return $data;
    }

    // ------------------------------------------------------------------ account operations (called by UserShell)

    /** throws when the node cannot be reached: the account must not be saved in that case */
    public static function userCreate($node, $username, $password)
    {
        self::must($node, "POST", "/api/user/create", ["u" => (string) $username, "p" => (string) $password]);
    }

    public static function userPassword($node, $username, $password)
    {
        list($ok) = self::call($node, "POST", "/api/user/password", ["u" => (string) $username, "p" => (string) $password], 20);
        return $ok;
    }

    public static function userDelete($node, $username)
    {
        list($ok) = self::call($node, "POST", "/api/user/delete", ["u" => (string) $username], 30);
        return $ok;      // when it fails, the next reconcile removes the account (it is no longer in the active list)
    }

    public static function userKill($node, $username)
    {
        list($ok) = self::call($node, "POST", "/api/user/kill", ["u" => (string) $username], 10);
        return $ok;
    }

    public static function killPids($node, array $pids)
    {
        $pids = array_values(array_filter(array_map('intval', $pids), function ($p) {
            return $p > 1;
        }));
        if (!$pids) {
            return true;
        }
        list($ok) = self::call($node, "POST", "/api/kill", ["pids" => $pids], 10);
        return $ok;
    }

    /** "n3:1234" (a session of node 3) => [3, 1234]; anything else => null */
    public static function parsePid($pid)
    {
        if (is_string($pid) && preg_match('/^n(\d+):(\d+)$/', $pid, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        return null;
    }

    // ------------------------------------------------------------------ polling (cron)

    /**
     * Reads every enabled node. Returns
     *   deltas => [username => [downloadBytes, uploadBytes]]  new traffic since the last poll
     *   online => [username => [["ip" =>, "pid" => "n3:1234"], ...]]
     *   state  => the new baseline; hand it to commit() once the traffic is saved
     */
    public static function pollAll()
    {
        $res   = ["deltas" => [], "online" => [], "state" => null, "polled" => 0];
        $old   = self::readJson("node_usage_state.json");
        $new   = $old;
        $fail  = self::readJson("node_fail.json");
        $now   = time();
        $health = self::readJson("node_health.json");
        $changedFail = false;

        foreach (self::all() as $node) {
            $id = (int) $node->id;
            if ((int) $node->enabled !== 1) {
                continue;
            }
            if (isset($fail[$id]) && $fail[$id] > $now) {
                continue;               // down: do not wait for it on every run
            }
            list($ok, $d, $err) = self::call($node, "GET", "/api/usage", null, 4);
            if (!$ok || !isset($d["users"]) || !is_array($d["users"])) {
                $fail[$id] = $now + 15;
                $changedFail = true;
                $health[$id] = ["ts" => $now, "ok" => false, "error" => $ok ? "پاسخ نامعتبر" : $err] + (isset($health[$id]) ? $health[$id] : []);
                continue;
            }
            if (isset($fail[$id])) {
                unset($fail[$id]);
                $changedFail = true;
            }
            $res["polled"]++;
            $owned = array_flip(db('users')->where('node_id', $id)->pluck('username')->toArray());
            $base  = isset($old[$id]) && is_array($old[$id]) ? $old[$id] : [];
            $cur   = [];
            foreach ($d["users"] as $u => $c) {
                if (!isset($owned[$u]) || !is_array($c) || count($c) < 2) {
                    continue;
                }
                $dl = (float) $c[0];
                $ul = (float) $c[1];
                $cur[$u] = [$dl, $ul];
                if (isset($base[$u])) {
                    $ddl = $dl - $base[$u][0];
                    $dul = $ul - $base[$u][1];
                    if ($ddl < 0 || $dul < 0) {          // the node's counters restarted
                        $ddl = $dl;
                        $dul = $ul;
                    }
                } else {
                    $ddl = $dl;                          // counted from the moment the account was made on this node
                    $dul = $ul;
                }
                if ($ddl > 0 || $dul > 0) {
                    $res["deltas"][$u] = [
                        (isset($res["deltas"][$u]) ? $res["deltas"][$u][0] : 0) + $ddl,
                        (isset($res["deltas"][$u]) ? $res["deltas"][$u][1] : 0) + $dul,
                    ];
                }
            }
            $new[$id] = $cur;
            if (!empty($d["online"]) && is_array($d["online"])) {
                foreach ($d["online"] as $u => $sessions) {
                    if (!isset($owned[$u]) || !is_array($sessions)) {
                        continue;
                    }
                    foreach ($sessions as $s) {
                        if (isset($s["pid"])) {
                            $res["online"][$u][] = ["ip" => (string) (isset($s["ip"]) ? $s["ip"] : ""), "pid" => "n" . $id . ":" . (int) $s["pid"]];
                        }
                    }
                }
            }
            $health[$id] = ["ts" => $now, "ok" => true, "error" => "", "info" => isset($d["info"]) ? $d["info"] : null];
            if ($now - (int) $node->last_seen >= 20) {
                try {
                    db('nodes')->where('id', $id)->update(["last_seen" => $now, "last_error" => ""]);
                } catch (\Throwable $e) {
                }
            }
        }
        // nodes that no longer exist
        foreach (array_keys($new) as $k) {
            if (!self::find($k)) {
                unset($new[$k]);
            }
        }
        if ($changedFail) {
            self::writeJson("node_fail.json", $fail);
        }
        self::writeJson("node_health.json", $health);
        $res["state"] = $new;
        return $res;
    }

    /** the baseline moves only after the traffic of this poll is safely stored */
    public static function commit($state)
    {
        if (is_array($state)) {
            self::writeJson("node_usage_state.json", $state);
        }
    }

    public static function saveOnline($online)
    {
        self::writeJson("node_online.json", ["ts" => time(), "users" => $online]);
    }

    /** sessions of node accounts seen by the last poll */
    public static function cachedOnline()
    {
        $d = self::readJson("node_online.json");
        if (empty($d["ts"]) || time() - (int) $d["ts"] > self::STALE_SECS || empty($d["users"]) || !is_array($d["users"])) {
            return [];
        }
        return $d["users"];
    }

    public static function health()
    {
        return self::readJson("node_health.json");
    }

    // ------------------------------------------------------------------ reconcile (cron, every minute)

    /**
     * Sends each node the list of accounts that must exist there (active ones). The agent creates what is missing,
     * fixes changed passwords and removes the accounts it created that are no longer wanted (expired, deleted,
     * moved away). This repairs a node that was offline or reinstalled.
     */
    public static function reconcile()
    {
        foreach (self::all() as $node) {
            if ((int) $node->enabled !== 1) {
                continue;
            }
            try {
                $rows = db('users')->where('node_id', (int) $node->id)->where('status', 'active')
                    ->select('username', 'password')->get();
            } catch (\Throwable $e) {
                continue;                 // never send a list that could be empty because of a database error
            }
            $list = [];
            foreach ($rows as $r) {
                if ((string) $r->password !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', (string) $r->username)) {
                    $list[] = ["u" => $r->username, "p" => (string) $r->password];
                }
            }
            list($ok, , $err) = self::call($node, "POST", "/api/users/sync", ["users" => $list], 120);
            if (!$ok) {
                try {
                    db('nodes')->where('id', (int) $node->id)->update(["last_error" => substr((string) $err, 0, 250)]);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /** push the speed limits (username => Mbit/s) of the accounts on one node */
    public static function pushLimits($node, array $limits)
    {
        list($ok) = self::call($node, "POST", "/api/limits", ["users" => (object) $limits], 15);
        return $ok;
    }

    // ------------------------------------------------------------------ move an account

    /**
     * Moves an account to another server (0 = master). The account is made on the target first; only
     * then it is removed from the source, so a failure leaves it working where it was.
     */
    public static function moveUser($userRow, $targetId)
    {
        $targetId = (int) $targetId;
        $fromId   = (int) $userRow->node_id;
        if ($fromId === $targetId) {
            return;
        }
        $username = $userRow->username;
        $from = $fromId > 0 ? self::find($fromId) : null;
        $to   = $targetId > 0 ? self::find($targetId) : null;
        if ($targetId > 0 && (!$to || (int) $to->enabled !== 1)) {
            throw new \RuntimeException("سرور مقصد پیدا نشد یا غیرفعال است");
        }
        $active = $userRow->status === "active";

        // 1) make it on the target (an expired / disabled account has no server user anywhere)
        if ($active) {
            if ($to) {
                self::userCreate($to, $username, $userRow->password);
            } else {
                UserShell::localCreateUser($username, $userRow->password);
            }
        }
        // 2) the database now points to the target
        db('users')->where('id', (int) $userRow->id)->update(["node_id" => $targetId > 0 ? $targetId : null]);
        self::hint($username, $targetId);
        // 3) remove it from the source (kills its connections there)
        if ($active) {
            if ($from) {
                self::userDelete($from, $username);
            } else {
                UserShell::localDeleteUser($username);
            }
        }
        // the baseline of the old node is dropped; the new node counts from zero
        $st = self::readJson("node_usage_state.json");
        if ($fromId > 0 && isset($st[$fromId][$username])) {
            unset($st[$fromId][$username]);
            self::writeJson("node_usage_state.json", $st);
        }
    }
}
