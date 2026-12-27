<?php

namespace App\Libraries;

/**
 * Stepped fair-use speed limit for SSH accounts (same idea as the WireGuard panel).
 *
 * When it is on, every account whose usage in the current 30-day month passed a step is slowed down
 * to that step's speed; the more it used, the lower the speed. The month runs from the account's start
 * date, so a 2- or 3-month plan gets a fresh month of usage every 30 days. Off = nobody is limited.
 *
 * The limit is put on the client's own SSH connection (both directions) with `tc` police filters, so it
 * works whether the client reaches sshd directly (public NIC / GRE tunnel) or through a local wrapper
 * (stunnel, websocket: loopback). One filter per live connection, refreshed by the cron loop every 10 s.
 * UDP through udpgw is not an SSH connection and is not limited.
 */
class FairUse
{
    const MAX_TIERS   = 6;
    const MAX_CONNS   = 2000;
    const MONTH_SECS  = 2592000;       // 30 days
    const MB_PER_GB   = 1024;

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

    /** numbers typed with Persian / Arabic digits or a Persian decimal point */
    private static function num($v)
    {
        $v = strtr((string) $v, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٫' => '.', ',' => '.', '،' => '.',
        ]);
        return is_numeric($v) ? (float) $v : null;
    }

    public static function clean($in)
    {
        $in    = is_array($in) ? $in : [];
        $tiers = [];
        if (!empty($in['tiers']) && is_array($in['tiers'])) {
            foreach (array_slice($in['tiers'], 0, self::MAX_TIERS) as $t) {
                $gb = self::num(isset($t['gb']) ? $t['gb'] : null);
                $mb = self::num(isset($t['mbit']) ? $t['mbit'] : null);
                if ($gb === null || $mb === null || $gb < 1 || $mb < 0.5) {
                    continue;
                }
                $tiers[(string) round(min($gb, 100000), 2)] = ['gb' => round(min($gb, 100000), 2), 'mbit' => round(min($mb, 10000), 2)];
            }
        }
        $tiers = array_values($tiers);
        usort($tiers, function ($a, $b) {
            return $a['gb'] <=> $b['gb'];
        });
        return ['enabled' => !empty($in['enabled']), 'tiers' => $tiers];
    }

    public static function settings()
    {
        $s = self::clean(self::readJson('fair_use.json'));
        if (!$s['tiers']) {
            // suggested steps shown the first time (same as the WireGuard panel)
            $s['tiers'] = [['gb' => 70, 'mbit' => 3], ['gb' => 100, 'mbit' => 2], ['gb' => 130, 'mbit' => 1.5]];
        }
        return $s;
    }

    public static function save($in)
    {
        $s = self::clean($in);
        if ($s['enabled'] && !$s['tiers']) {
            throw new \RuntimeException('حداقل یک پله (حجم و سرعت) لازم است. سرعت حداقل ۰٫۵ مگابیت.');
        }
        self::writeJson('fair_use.json', $s);
        return self::settings();
    }

    public static function state()
    {
        return self::readJson('fair_use_state.json');
    }

    /** speed (Mbit/s) for this usage: the step with the highest volume that was passed; null = not limited */
    public static function rateFor($usedMb, $tiers)
    {
        $rate = null;
        foreach ($tiers as $t) {
            if ($usedMb >= $t['gb'] * self::MB_PER_GB) {
                $rate = $t['mbit'];
            }
        }
        return $rate;
    }

    /**
     * Usage (MB) in the current 30-day month of the account. Month borders run from the start date;
     * the total at each border is kept in storage/fair_use_months.json as [anchor, month index, base MB].
     */
    public static function monthUsage($username, $anchor, $totalMb, $now, array &$months)
    {
        $idx = max(0, (int) floor(($now - $anchor) / self::MONTH_SECS));
        $e   = isset($months[$username]) ? $months[$username] : null;
        if ($e === null) {
            // first time seen: in the first month the whole usage belongs to it, later months count from now
            $months[$username] = [$anchor, $idx, $idx === 0 ? 0 : $totalMb];
            return $idx === 0 ? $totalMb : 0;
        }
        if ($totalMb < $e[2] - 0.001) {
            // traffic was reset by the admin: it counts from zero again
            $e[2] = 0;
        }
        if ((int) $e[0] !== (int) $anchor) {
            // start date changed (renewal "from today"): new month 0; keep counting from what is there now
            $months[$username] = [$anchor, 0, $totalMb];
            return 0;
        }
        if ((int) $e[1] !== $idx) {
            $months[$username] = [$anchor, $idx, $totalMb];
            return 0;
        }
        $months[$username] = [$anchor, $idx, $e[2]];
        return max(0, $totalMb - $e[2]);
    }

    private static function tcBin()
    {
        foreach (['/usr/sbin/tc', '/sbin/tc'] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return null;
    }

    private static function ipBin()
    {
        foreach (['/usr/sbin/ip', '/sbin/ip', '/usr/bin/ip', '/bin/ip'] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return 'ip';
    }

    private static function validDev($d)
    {
        return is_string($d) && preg_match('/^[A-Za-z0-9_.:@-]{1,32}$/', $d);
    }

    /** live SSH client sockets: [[user, ip, port], ...] */
    private static function connections()
    {
        $port = \App\Libraries\UserShell::sshdPort();
        if ($port < 1 || isDevMode()) {
            return [null, 0];
        }
        $text = (string) @shell_exec("sudo -n ss -H -tnp state established '( sport = :$port )' 2>/dev/null; echo __RC:\$?");
        if (!preg_match('/__RC:0\s*$/', $text)) {
            return [null, $port];
        }
        $out = [];
        foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
            $pos = strpos($line, 'users:');
            if ($pos === false || !preg_match_all('/pid=(\d+)/', $line, $m)) {
                continue;
            }
            $cols = preg_split('/\s+/', trim(substr($line, 0, $pos)));
            $peer = end($cols);
            if ($peer === false || ($c = strrpos($peer, ':')) === false) {
                continue;
            }
            $ip = trim(substr($peer, 0, $c), '[]');
            $pt = (int) substr($peer, $c + 1);
            if (stripos($ip, '::ffff:') === 0) {
                $ip = substr($ip, 7);
            }
            if ($pt < 1 || $pt > 65535 || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            foreach (array_unique($m[1]) as $pid) {
                $name = self::pidUser($pid);
                if ($name === null || $name === 'root') {
                    continue;
                }
                $out[] = [$name, $ip, $pt];
                break;
            }
        }
        return [$out, $port];
    }

    private static function pidUser($pid)
    {
        $status = @file_get_contents('/proc/' . (int) $pid . '/status');
        if ($status === false || !preg_match('/^Uid:\s+(\d+)/m', $status, $m)) {
            return null;
        }
        if ((int) $m[1] === 0) {
            return 'root';
        }
        $pw = function_exists('posix_getpwuid') ? @posix_getpwuid((int) $m[1]) : false;
        return $pw ? $pw['name'] : null;
    }

    /** the interface the packets to this peer leave by (lo for loopback / the server's own addresses) */
    private static function devFor($ip, array &$cache)
    {
        if (isset($cache[$ip])) {
            return $cache[$ip];
        }
        $dev = null;
        $txt = (string) @shell_exec(self::ipBin() . ' -o route get ' . escapeshellarg($ip) . ' 2>/dev/null');
        if (preg_match('/\bdev\s+(\S+)/', $txt, $m) && self::validDev($m[1])) {
            $dev = $m[1];
        }
        return $cache[$ip] = $dev;
    }

    private static function police($mbit)
    {
        $mbit  = (float) $mbit;
        $burst = max(64, (int) ($mbit * 1000 / 8 * 0.15));      // about 150 ms of traffic
        return 'police rate ' . (int) round($mbit * 1000) . 'kbit burst ' . $burst . 'k mtu 64k drop';
    }

    /** tc batch lines for one interface; $conns = [[ip, port, mbit], ...] */
    private static function lines($dev, array $conns, $sshdPort)
    {
        $l = ['qdisc add dev ' . $dev . ' clsact'];
        foreach ($conns as $c) {
            list($ip, $pt, $mbit) = $c;
            $pol = self::police($mbit);
            $v6  = strpos($ip, ':') !== false;
            $pr  = $v6 ? 'ipv6' : 'ip';
            $m   = $v6 ? 'ip6' : 'ip';
            $net = $v6 ? '/128' : '/32';
            if ($dev === 'lo') {
                // both directions pass lo's egress: sshd -> wrapper (download) and wrapper -> sshd (upload)
                $l[] = "filter add dev $dev egress prio 10 protocol $pr u32 match $m sport $sshdPort 0xffff match $m dport $pt 0xffff $pol";
                $l[] = "filter add dev $dev egress prio 10 protocol $pr u32 match $m sport $pt 0xffff match $m dport $sshdPort 0xffff $pol";
            } else {
                $l[] = "filter add dev $dev egress prio 10 protocol $pr u32 match $m dst {$ip}{$net} match $m dport $pt 0xffff $pol";
                $l[] = "filter add dev $dev ingress prio 10 protocol $pr u32 match $m src {$ip}{$net} match $m sport $pt 0xffff $pol";
            }
        }
        return $l;
    }

    private static function runTc($args, $stdin = null)
    {
        $tc = self::tcBin();
        if ($tc === null) {
            return [127, 'tc (iproute2) is not installed'];
        }
        $cmd  = 'sudo -n ' . $tc . ' ' . $args;
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return [126, 'cannot run tc'];
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $so = stream_get_contents($pipes[1]);
        $se = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        return [$rc, trim($se . ' ' . $so)];
    }

    private static function hasClsact($dev)
    {
        $tc = self::tcBin();
        if ($tc === null) {
            return false;
        }
        return strpos((string) @shell_exec($tc . ' qdisc show dev ' . escapeshellarg($dev) . ' 2>/dev/null'), 'clsact') !== false;
    }

    /** one cron run: work out who is limited and put the filters on the interfaces */
    /** read-only: usernames of the active accounts limited by the rule right now (online or not) */
    public static function limitedUsernames()
    {
        $s = self::settings();
        if (!$s['enabled']) {
            return [];
        }
        $months = self::readJson('fair_use_months.json');
        $now = time();
        $out = [];
        $rows = db('users')->leftJoin('traffics', 'traffics.username', '=', 'users.username')
            ->where('users.status', 'active')->where('users.start_date', '>', 0)
            ->where(function ($q) { $q->whereNull('users.traffic')->orWhere('users.traffic', '<=', 0); })   // only unlimited-volume accounts
            ->select('users.username', 'users.start_date', 'traffics.total')->get();
        foreach ($rows as $r) {
            $used = self::monthUsage($r->username, (int) $r->start_date, (float) $r->total, $now, $months);
            if (self::rateFor($used, $s['tiers']) !== null) {
                $out[] = $r->username;
            }
        }
        return $out;
    }

    public static function countLimited()
    {
        return count(self::limitedUsernames());
    }

    /** read-only: the speed (Mbit/s) an account is limited to right now, or null (used by the users list) */
    public static function previewRate($username, $anchor, $totalMb, $trafficLimit = 0)
    {
        if ((float) $trafficLimit > 0) {
            return null;                       // volume accounts are never speed-limited
        }
        static $s = null, $months = null;
        if ($s === null) {
            $s      = self::settings();
            $months = $s['enabled'] ? self::readJson('fair_use_months.json') : [];
        }
        if (!$s['enabled'] || $anchor < 1) {
            return null;
        }
        $copy = $months;                       // monthUsage updates its array: work on a copy, never save it
        $used = self::monthUsage($username, (int) $anchor, (float) $totalMb, time(), $copy);
        return self::rateFor($used, $s['tiers']);
    }

    /** accounts that live on a node: the node agent applies the limit; here only the per-account rate is worked out and sent */
    private static function tickNodes($s, $now)
    {
        if (!\App\Libraries\Nodes::has()) {
            return;
        }
        $st   = self::readJson('fair_use_nodes.json');       // nodeId => [sig, ts]
        $months = null;
        foreach (\App\Libraries\Nodes::all() as $node) {
            $id = (int) $node->id;
            if ((int) $node->enabled !== 1) {
                continue;
            }
            $limits = [];
            if ($s['enabled']) {
                if ($months === null) {
                    $months = self::readJson('fair_use_months.json');
                }
                $rows = db('users')->leftJoin('traffics', 'traffics.username', '=', 'users.username')
                    ->where('users.node_id', $id)->where('users.status', 'active')->where('users.start_date', '>', 0)
                    ->where(function ($q) { $q->whereNull('users.traffic')->orWhere('users.traffic', '<=', 0); })   // only unlimited-volume accounts
            ->select('users.username', 'users.start_date', 'traffics.total')->get();
                foreach ($rows as $r) {
                    $used = self::monthUsage($r->username, (int) $r->start_date, (float) $r->total, $now, $months);
                    $rate = self::rateFor($used, $s['tiers']);
                    if ($rate !== null) {
                        $limits[$r->username] = $rate;
                    }
                }
            }
            ksort($limits);
            $sig  = sha1(json_encode($limits));
            $prev = isset($st[$id]) ? $st[$id] : null;
            if ($prev && $prev[0] === $sig && $now - (int) $prev[1] < 60) {
                continue;
            }
            if (!$s['enabled'] && $prev && $prev[0] === $sig) {
                continue;             // already told the node "no limits"
            }
            if (\App\Libraries\Nodes::pushLimits($node, $limits)) {
                $st[$id] = [$sig, $now];
            }
        }
        if ($months !== null) {
            self::writeJson('fair_use_months.json', $months);
        }
        self::writeJson('fair_use_nodes.json', $st);
    }

    public static function tick()
    {
        $s       = self::settings();
        try {
            self::tickNodes($s, time());
        } catch (\Throwable $e) {
            @error_log('fair-use nodes: ' . $e->getMessage());
        }
        $applied = self::readJson('fair_use_applied.json');       // dev => signature
        if (!$s['enabled'] && !$applied) {
            return;
        }
        $now      = time();
        $desired  = [];       // dev => [[ip, port, mbit], ...]
        $limited  = [];       // user => mbit
        $error    = '';
        $sshdPort = 0;
        $months   = self::readJson('fair_use_months.json');

        if ($s['enabled']) {
            list($conns, $sshdPort) = self::connections();
            if ($conns === null) {
                return;                // ss could not be read this time: keep what is applied
            }
            $names = [];
            foreach ($conns as $c) {
                $names[$c[0]] = 1;
            }
            $usage = [];
            if ($names) {
                $rows = db('users')->leftJoin('traffics', 'traffics.username', '=', 'users.username')
                    ->whereIn('users.username', array_keys($names))
                    ->where('users.status', 'active')
                    ->where('users.start_date', '>', 0)
                    ->where(function ($q) { $q->whereNull('users.traffic')->orWhere('users.traffic', '<=', 0); })   // only unlimited-volume accounts
            ->select('users.username', 'users.start_date', 'traffics.total')->get();
                foreach ($rows as $r) {
                    $total = (float) $r->total;
                    $used  = self::monthUsage($r->username, (int) $r->start_date, $total, $now, $months);
                    $rate  = self::rateFor($used, $s['tiers']);
                    if ($rate !== null) {
                        $usage[$r->username] = $rate;
                    }
                }
            }
            $cache = [];
            $n     = 0;
            foreach ($conns as $c) {
                if (!isset($usage[$c[0]]) || ++$n > self::MAX_CONNS) {
                    continue;
                }
                $dev = self::devFor($c[1], $cache);
                if ($dev === null) {
                    continue;
                }
                $desired[$dev][] = [$c[1], $c[2], $usage[$c[0]]];
                $limited[$c[0]]  = $usage[$c[0]];
            }
            // forget deleted accounts once an hour
            $old = self::state();
            $pruned = isset($old['pruned']) ? (int) $old['pruned'] : 0;
            if ($months && $now - $pruned > 3600) {
                $keep = db('users')->whereIn('username', array_keys($months))->pluck('username')->toArray();
                $months = array_intersect_key($months, array_flip($keep));
                $pruned = $now;
            }
            self::writeJson('fair_use_months.json', $months);
        }

        foreach (array_unique(array_merge(array_keys($desired), array_keys($applied))) as $dev) {
            if (!self::validDev($dev)) {
                unset($applied[$dev]);
                continue;
            }
            $conns = isset($desired[$dev]) ? $desired[$dev] : [];
            usort($conns, function ($a, $b) {
                return strcmp($a[0] . ':' . $a[1], $b[0] . ':' . $b[1]);
            });
            $sig = $conns ? sha1(implode("\n", self::lines($dev, $conns, $sshdPort))) : '';
            if ($sig === '' && !isset($applied[$dev])) {
                continue;
            }
            if ($sig !== '' && isset($applied[$dev]) && $applied[$dev] === $sig && self::hasClsact($dev)) {
                continue;
            }
            self::runTc('qdisc del dev ' . escapeshellarg($dev) . ' clsact');
            if ($sig === '') {
                unset($applied[$dev]);
                continue;
            }
            list($rc, $msg) = self::runTc('-force -batch -', implode("\n", self::lines($dev, $conns, $sshdPort)) . "\n");
            if ($rc === 0 && $msg === '') {
                $applied[$dev] = $sig;
            } else {
                unset($applied[$dev]);
                $error = $msg !== '' ? $msg : ('tc exit ' . $rc);
                if (stripos($error, 'password') !== false || stripos($error, 'sudo') !== false) {
                    $error = 'اجازهٔ sudo برای tc نیست؛ پنل خودش در چند دقیقه این را اصلاح می‌کند (بروزرسانی خودکار)؛ اگر نشد: rocket-panel --update';
                }
                @error_log('fair-use tc ' . $dev . ': ' . $error);
            }
        }
        self::writeJson('fair_use_applied.json', $applied);
        self::writeJson('fair_use_state.json', [
            'ts' => $now, 'users' => count($limited), 'limited' => $limited, 'error' => $error,
            'pruned' => isset($pruned) ? $pruned : 0,
        ]);
    }
}
