<?php

/**
 * By RocketAp
 * Github: https://github.com/rocket-ap
 */

namespace App\Models;

use \App\Libraries\UserShell;
use \App\Models\Settings;
use \App\Models\Users;

class Cronjob extends \App\Models\BaseModel
{


    public function init()
    {

        //secound values
        $schedules = [
            'multiUser'         => 1,
            'expiredUsers'      => 120,
            'syncTraffic'       => 1,
            'syncSysUsers'      => 60,
            'limitedTraffic'    => 5,
            'fairUse'           => 10,
            'nodeSync'          => 5,
            'nodeReconcile'     => 60,
            'appLastVersion'    => 86400,
            'tgBackup'          => 10,
            'tgUsage'           => 60,
            'tgExpiry'          => 900,
            'reapInactive'      => 300,
            'netTuneOnce'       => 60
        ];


        $calcTraffic = Settings::getSetting("calc_traffic");
        if ($calcTraffic == 0) {
            unset($schedules["syncTraffic"]);
        }

        $lastExecutionFile =  PATH_STORAGE . DS . "cron.json";

        // read the schedule state once per tick (was once per task)
        $data = [];
        if (is_file($lastExecutionFile)) {
            $decoded = json_decode((string) @file_get_contents($lastExecutionFile), true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        $currentTime = time();
        $changed     = false;

        foreach ($schedules as $key => $interval) {
            $lastExecutionTime = isset($data[$key]) ? (int) $data[$key] : 0;

            if ($currentTime - $lastExecutionTime >= $interval) {
                $data[$key] = $currentTime;
                $changed    = true;
                try {
                    $this->$key();
                } catch (\Throwable $e) {
                    // one failing task must not stop the others
                    @error_log("cron {$key}: " . $e->getMessage());
                }
                echo "Process '{$key}' executed at " . date('Y-m-d H:i:s') . "\n";
            }
        }

        if ($changed) {
            @file_put_contents($lastExecutionFile, json_encode($data), LOCK_EX);
        }
    }


    /**
     * Nodes: read every node's per-account traffic and online list, add the new traffic to the same tables
     * the local accounting uses, and keep the online list for the "online users" pages and the multi-user rule.
     */
    public function nodeSync()
    {
        if (!\App\Libraries\Nodes::has()) {
            return;
        }
        $lock = @fopen(PATH_STORAGE . DS . "node_sync.lock", "c");
        if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) {
            return;                // the previous run is still talking to a slow node
        }
        try {
            $res = \App\Libraries\Nodes::pollAll();
            if ($res["polled"] === 0 && !$res["deltas"]) {
                \App\Libraries\Nodes::saveOnline([]);
                return;
            }
            $mb  = 1048576;
            $now = time();
            if ($res["deltas"]) {
                \App\Models\Traffics::ensureDaily();
                $conn = \Illuminate\Database\Capsule\Manager::connection();
                $conn->beginTransaction();
                try {
                    $this->saveTrafficBatch($res["deltas"], $mb, $now);
                    $sumDl = 0;
                    $sumUl = 0;
                    foreach ($res["deltas"] as $d) {
                        $sumDl += $d[0] / $mb;
                        $sumUl += $d[1] / $mb;
                    }
                    \App\Models\Traffics::addDaily($sumDl, $sumUl, $now);
                    $conn->commit();
                } catch (\Throwable $e) {
                    $conn->rollBack();
                    @error_log("nodeSync: " . $e->getMessage());
                    return;        // the baseline stays: the same traffic is counted again next time
                }
            }
            \App\Libraries\Nodes::commit($res["state"]);
            \App\Libraries\Nodes::saveOnline($res["online"]);
        } finally {
            if ($lock) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        }
    }

    /** every minute: make each node match the active accounts assigned to it */
    public function nodeReconcile()
    {
        if (!\App\Libraries\Nodes::has()) {
            return;
        }
        \App\Libraries\Nodes::reconcile();
    }

    /** stepped fair-use speed limit (settings: users page, "محدودیت سرعت") */
    public function fairUse()
    {
        \App\Libraries\FairUse::tick();
    }

    public function tgBackup()
    {
        \App\Libraries\TgNotify::cronBackup();
    }

    public function tgUsage()
    {
        \App\Libraries\TgNotify::cronUsage();
    }

    public function tgExpiry()
    {
        \App\Libraries\TgNotify::cronExpiry();
    }

    public function appLastVersion()
    {
        $lastVersion = githubLastVersion();

        if ($lastVersion) {
            @file_put_contents(PATH_STORAGE . DS . "last_version.txt", $lastVersion);
        }
    }

    /**
     * Follow-up of an update that was started by an OLDER installer: that script cannot apply the network tuning
     * shipped with this version. While the marker file is missing and the updater on disk is already the new one,
     * run it once more (a few tries at most, never while an update is running).
     */
    public function netTuneOnce()
    {
        $tool = "/usr/local/sbin/rocket-panel";
        if ((is_file("/var/lib/rocket-net-v1") && is_file("/var/lib/rocket-quic-v1") && is_file("/var/lib/rocket-ka-v1") && is_file("/var/lib/rocket-lite-v1") && is_file("/var/lib/rocket-lb-v2") && is_file("/var/lib/rocket-tc-v1")) || !is_file($tool)) {
            return;
        }
        if (strpos((string) @file_get_contents($tool), "rocket-tc-v1") === false) {
            return;     // the updater on disk is still the old one
        }
        $state = PATH_STORAGE . DS . "net_tune_tries_v6.txt";
        $tries = (int) @file_get_contents($state);
        if ($tries >= 4) {
            return;
        }
        if (trim((string) @shell_exec("pgrep -f 'rocket-panel --update' 2>/dev/null")) !== '') {
            return;
        }
        @file_put_contents($state, (string) ($tries + 1));
        $log = PATH_STORAGE . DS . "update.log";
        @file_put_contents($log, "[" . date("Y-m-d H:i:s") . "] بروزرسانی خودکار برای اعمال تنظیمات شبکه\n", FILE_APPEND);
        @exec("setsid nohup sudo -n " . $tool . " --update >> " . escapeshellarg($log) . " 2>&1 < /dev/null &");
    }

    /** accounts that exist in the database but not on the server (e.g. after a restore) */
    public function syncSysUsers()
    {
        (new \App\Models\Backup())->syncSysUsers(300);
    }

    private function reapLog($line)
    {
        $f = PATH_STORAGE . DS . "reaper.log";
        if (is_file($f) && filesize($f) > 200000) {
            @file_put_contents($f, "");
        }
        @file_put_contents($f, date('Y-m-d H:i:s') . " " . $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * safety net: an expired / disabled account that is still on the server (a failed `userdel`,
     * a restore, a manual change) is removed, so it cannot connect again
     */
    public function reapInactive()
    {
        $this->reapPending();

        $inPasswd = [];
        foreach ((array) @file("/etc/passwd", FILE_IGNORE_NEW_LINES) as $line) {
            $inPasswd[strstr($line, ":", true)] = true;
        }
        $budget = microtime(true) + 20;
        $done   = 0;
        foreach (db('users')->where('status', '!=', 'active')->select('username', 'status')->get() as $row) {
            if (!isset($inPasswd[$row->username])) {
                continue;
            }
            if ($done >= 100 || microtime(true) > $budget) {
                break;
            }
            try {
                UserShell::deleteUser($row->username);
                $this->reapLog((UserShell::userExists($row->username) ? "COULD NOT remove" : "removed") . " leftover server user ({$row->status}): {$row->username}");
                $done++;
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * accounts that were deleted while their server user could not be removed (`userdel` failed): the
     * database row is gone, so reapInactive() would never see them. Retry until they are really gone,
     * but never remove a name that has an active account again (it was created anew in the meantime).
     */
    private function reapPending()
    {
        $budget = microtime(true) + 15;
        foreach (UserShell::pendingList() as $name) {
            if (microtime(true) > $budget) {
                break;
            }
            try {
                if (!UserShell::userExists($name)) {
                    UserShell::pendingRemove($name);
                    continue;
                }
                if (db('users')->where('username', $name)->where('status', 'active')->count() > 0) {
                    UserShell::pendingRemove($name);
                    continue;
                }
                UserShell::deleteUser($name);
                $this->reapLog((UserShell::userExists($name) ? "COULD NOT remove" : "removed") . " leftover server user (deleted account): {$name}");
            } catch (\Throwable $e) {
            }
        }
    }

    private function multiUser()
    {
        $multiuser   = Settings::getSetting("multiuser");
        $onlineUsers = UserShell::onlineUsers();
        $uModel      = new Users();

        // the same snapshot feeds the "online users" pages (no second lsof run)
        setLocalOnlienUsers($onlineUsers);

        if (empty($onlineUsers)) {
            return;
        }

        // one query for every online account instead of one per account
        $rows = db('users')->whereIn('username', array_keys($onlineUsers))
            ->select('username', 'admin_uname', 'start_date', 'expiry_days', 'limit_users', 'status')->get();
        $frozen = array_flip(\App\Agency\Agency::frozenOwnerUsernames());

        foreach ($rows as $userInfo) {
            $username = $userInfo->username;
            $users    = $onlineUsers[$username];

            // expired / disabled accounts must never stay connected (or come back): cut them and remove the server user
            if ($userInfo->status !== 'active') {
                foreach ($users as $u) {
                    UserShell::killUser(isset($u["pid"]) ? $u["pid"] : 0);
                }
                UserShell::deleteUser($username);
                $this->reapLog("online while {$userInfo->status}: {$username}");
                continue;
            }

            if (!$userInfo->start_date) {
                $startDate = date("Y/m/d");
                $endDate   = date('Y/m/d', strtotime($startDate . " + {$userInfo->expiry_days} days"));
                $uModel->updateExpirydates($username, $startDate, $endDate);
            }

            // a frozen reseller's accounts may not stay connected (accounts themselves are untouched)
            if (isset($frozen[$userInfo->admin_uname])) {
                foreach ($users as $u) {
                    UserShell::killUser(isset($u["pid"]) ? $u["pid"] : 0);
                }
                continue;
            }

            // keep the oldest connections, drop the extra ones; the account itself is never disabled
            if ($multiuser && count($users) > $userInfo->limit_users) {
                UserShell::disableMultiUser($username, $users, $userInfo->limit_users);
            }
        }
    }

    /**
     * Traffic accounting from the kernel's own per-connection counters (`ss -tinp`):
     * bytes sent to / received from each SSH client socket. One cheap command per run,
     * instead of nethogs sniffing every packet for 5 seconds (that was the CPU hog).
     * Counted in MB like the rest of the panel. The first run only records a baseline.
     */
    public function syncTraffic()
    {
        $port = UserShell::sshdPort();
        if ($port < 1) {
            return;
        }
        $out = UserShell::connectionCounters($port);
        if ($out === null) {
            return;
        }

        // pid -> account name, from the online snapshot taken by multiUser a moment ago
        $pidUser = [];
        foreach ((array) getLocalOnlienUsers() as $username => $sessions) {
            foreach ((array) $sessions as $session) {
                if (!empty($session["pid"])) {
                    $pidUser[(string) $session["pid"]] = $username;
                }
            }
        }

        $stateFile = PATH_STORAGE . DS . "traffic_state2.json";
        $hadState  = is_file($stateFile);
        $old       = $hadState ? json_decode((string) @file_get_contents($stateFile), true) : [];
        $old       = is_array($old) ? $old : [];
        $new       = [];
        $perUser   = [];

        foreach ($out as $conn) {
            $user = null;
            foreach ($conn["pids"] as $pid) {
                if (isset($pidUser[$pid])) {
                    $user = $pidUser[$pid];
                    break;
                }
            }
            $key = $conn["peer"];     // ip:port is unique per established connection; the pid list can change after login, so it is not part of the key
            // a connection not yet matched to an account (login still in progress, online snapshot a moment old)
            // keeps NO baseline: its bytes are counted in full as soon as it is matched, instead of being lost
            if ($user === null && $hadState) {
                continue;
            }
            $new[$key] = [$conn["acked"], $conn["recv"]];
            if ($user === null || !$hadState) {
                continue;
            }
            $before = isset($old[$key]) ? $old[$key] : [0, 0];
            $dl = $conn["acked"] - $before[0];
            $ul = $conn["recv"]  - $before[1];
            if ($dl < 0 || $ul < 0) {      // counters restarted (reused port): count what is there now
                $dl = $conn["acked"];
                $ul = $conn["recv"];
            }
            if ($dl > 0 || $ul > 0) {
                if (!isset($perUser[$user])) {
                    $perUser[$user] = [0, 0];
                }
                $perUser[$user][0] += $dl;
                $perUser[$user][1] += $ul;
            }
        }
        $mb  = 1048576;
        $now = time();
        \App\Models\Traffics::ensureDaily();     // DDL must not run inside the transaction below
        // one transaction for the whole batch: thousands of single-row commits (one disk sync each) cost far more
        $conn = \Illuminate\Database\Capsule\Manager::connection();
        $conn->beginTransaction();
        try {
            $this->saveTrafficBatch($perUser, $mb, $now);
            $sumDl = 0;
            $sumUl = 0;
            foreach ($perUser as $d) {
                $sumDl += $d[0] / $mb;
                $sumUl += $d[1] / $mb;
            }
            \App\Models\Traffics::addDaily($sumDl, $sumUl, $now);
            $conn->commit();
            // the baseline moves only after the numbers are safely stored
            @file_put_contents($stateFile, json_encode($new), LOCK_EX);
        } catch (\Throwable $e) {
            $conn->rollBack();
            @error_log("syncTraffic: " . $e->getMessage());
        }
    }

    private function saveTrafficBatch($perUser, $mb, $now)
    {
        foreach ($perUser as $username => $d) {
            $dl = $d[0] / $mb;
            $ul = $d[1] / $mb;
            if ($dl + $ul < 0.0005) {
                continue;
            }
            $n = db("traffics")->where("username", $username)->update([
                "download" => new \Illuminate\Database\Query\Expression(sprintf("download + %.6F", $dl)),
                "upload"   => new \Illuminate\Database\Query\Expression(sprintf("upload + %.6F", $ul)),
                "total"    => new \Illuminate\Database\Query\Expression(sprintf("total + %.6F", $dl + $ul)),
                "utime"    => $now,
            ]);
            if (!$n) {
                try {
                    db("traffics")->insert(["username" => $username, "download" => $dl, "upload" => $ul, "total" => $dl + $ul, "ctime" => $now, "utime" => 0]);
                } catch (\Throwable $e) {
                    // row created by a parallel run: add to it instead
                    db("traffics")->where("username", $username)->update([
                        "download" => new \Illuminate\Database\Query\Expression(sprintf("download + %.6F", $dl)),
                        "upload"   => new \Illuminate\Database\Query\Expression(sprintf("upload + %.6F", $ul)),
                        "total"    => new \Illuminate\Database\Query\Expression(sprintf("total + %.6F", $dl + $ul)),
                    ]);
                }
            }
        }
    }

    /** accounts with a traffic cap (e.g. 50 MB tests): check often so they cannot overshoot */
    public function limitedTraffic()
    {
        $rows = db('users')
            ->join('traffics', 'traffics.username', '=', 'users.username')
            ->where('users.status', 'active')
            ->where('users.traffic', '>', 0)
            ->where('users.start_date', '>', 0)
            ->whereRaw('cp_traffics.total > cp_users.traffic')
            ->select('users.id', 'users.username')
            ->limit(200)->get();
        if (!$rows || !count($rows)) {
            return;
        }
        $uModel = new Users();
        foreach ($rows as $row) {
            UserShell::deactivateUser($row->username);
            $uModel->updateStatus($row->id, "expiry_traffic");
        }
    }

    public function expiredUsers()
    {
        // only the accounts that really are over (date or traffic), picked by the database
        $rows = db('users')
            ->leftJoin('traffics', 'traffics.username', '=', 'users.username')
            ->where('users.status', 'active')
            ->where('users.start_date', '>', 0)
            ->where(function ($q) {
                $q->where('users.end_date', '<', time())
                  ->orWhere(function ($q2) {
                      $q2->where('users.traffic', '>', 0)->whereRaw('cp_traffics.total > cp_users.traffic');
                  });
            })
            ->select('users.id', 'users.username', 'users.traffic', 'traffics.total as consumer_traffic')
            ->limit(500)->get();

        if (!$rows || !count($rows)) {
            return;
        }
        $uModel = new Users();
        foreach ($rows as $user) {
            $totalTraffic = $user->traffic;
            $cTraffic     = $user->consumer_traffic ? $user->consumer_traffic : 0;
            UserShell::deactivateUser($user->username);
            $uModel->updateStatus($user->id, ($totalTraffic && $cTraffic >= $totalTraffic) ? "expiry_traffic" : "expiry_date");
        }
    }
}
