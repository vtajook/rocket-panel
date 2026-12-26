<?php

/**
 * By RocketAp
 * Github: https://github.com/rocket-ap
 */

namespace App\Libraries;

if (!defined('PATH')) die();


class UserShell
{
    /** how many accounts are connected: taken from the snapshot the cron keeps fresh (no lsof, no directory listing) */
    public static function totalOnlineUsers()
    {
        $file = PATH_STORAGE . DS . "online.json";
        if (is_file($file) && time() - filemtime($file) < 120) {
            $list = json_decode((string) @file_get_contents($file), true);
            return is_array($list) ? count($list) : 0;
        }
        return count(self::onlineUsers());
    }

    /**
     * Online accounts. Fast path: one `ss` call, the account of each sshd process is read from
     * /proc (lsof walks every open file of every process and was the heaviest part of the cron).
     * Falls back to the lsof method when ss is not allowed.
     */
    /**
     * The port sshd really listens on. It differs from PORT_SSH (the port given to customers in their links)
     * when a TLS wrapper such as stunnel owns the public port and forwards to sshd on another one.
     * Found by looking at the listening sockets (cached 30s), so a changed sshd port needs no manual setting;
     * PORT_SSH_LOCAL / PORT_SSH are only the fallback when the sockets cannot be read.
     */
    public static function sshdPort()
    {
        $local = (int) getenv("PORT_SSH_LOCAL");
        $pub   = (int) getenv("PORT_SSH");
        $fallback = $local >= 1 ? $local : $pub;

        $cache = PATH_STORAGE . DS . "sshd_port.json";
        $c = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
        if (is_array($c) && isset($c["t"], $c["ports"], $c["pub"]) && $c["pub"] == $pub && time() - $c["t"] < 30) {
            $ports = $c["ports"];
        } else {
            $ports = [];
            $text = self::shellExec("sudo -n ss -H -ltnp 2>/dev/null; echo __RC:\$?");
            if (is_string($text) && preg_match('/__RC:0\s*$/', $text)) {
                foreach (explode("\n", $text) as $line) {
                    if (strpos($line, '"sshd"') !== false && preg_match('/\s\S*:(\d+)\s/', $line, $m)) {
                        $ports[(int) $m[1]] = (int) $m[1];
                    }
                }
                $ports = array_values($ports);
                @file_put_contents($cache, json_encode(["t" => time(), "pub" => $pub, "ports" => $ports]));
            }
        }
        if (!$ports) {
            return $fallback;
        }
        if ($local >= 1 && in_array($local, $ports)) {
            return $local;
        }
        if (in_array($pub, $ports)) {
            return $pub;
        }
        return (int) $ports[0];
    }

    /** who is connected: this server's sockets plus the sessions the nodes reported a moment ago */
    public static function onlineUsers()
    {
        $online = self::localOnlineUsers();
        foreach (\App\Libraries\Nodes::cachedOnline() as $name => $sessions) {
            foreach ($sessions as $s) {
                $online[$name][] = $s;
            }
        }
        return $online;
    }

    public static function localOnlineUsers()
    {
        $port = self::sshdPort();
        if ($port >= 1) {
            $text = self::shellExec("sudo -n ss -H -tnp state established '( sport = :$port )' 2>/dev/null; echo __RC:\$?");
            if (is_string($text) && preg_match('/__RC:0\s*$/', $text)) {
                return self::parseOnlineSs($text);
            }
        }
        return self::onlineUsersLsof();
    }

    public static function parseOnlineSs($text, $uidResolver = null)
    {
        $online = [];
        $skip   = ["sshd" => 1, "SSHD" => 1];
        foreach (preg_split("/\r\n|\n|\r/", (string) $text) as $line) {
            if (strpos($line, 'users:') === false || !preg_match_all('/pid=(\d+)/', $line, $m)) {
                continue;
            }
            $cols = preg_split('/\s+/', trim(substr($line, 0, strpos($line, 'users:'))));
            $peer = end($cols);
            if ($peer === false || ($c = strrpos($peer, ':')) === false) {
                continue;
            }
            $ip = trim(substr($peer, 0, $c), '[]');
            if (stripos($ip, '::ffff:') === 0) {
                $ip = substr($ip, 7);
            }
            foreach (array_unique($m[1]) as $pid) {
                $name = $uidResolver ? call_user_func($uidResolver, $pid) : self::pidUser($pid);
                if ($name === null || $name === 'root' || isset($skip[$name])) {
                    continue;
                }
                $online[$name][] = ["ip" => $ip, "pid" => (string) $pid];
                break;   // the unprivileged sshd of this connection found
            }
        }
        return $online;
    }

    private static function pidUser($pid)
    {
        $status = @file_get_contents("/proc/" . (int) $pid . "/status");
        if ($status === false || !preg_match('/^Uid:\s+(\d+)/m', $status, $m)) {
            return null;
        }
        if ((int) $m[1] === 0) {
            return 'root';
        }
        $pw = function_exists('posix_getpwuid') ? @posix_getpwuid((int) $m[1]) : false;
        return $pw ? $pw['name'] : null;
    }

    public static function onlineUsersLsof()
    {
        $onlineUsers = [];
        $sshPort = self::sshdPort();

        $output  = self::shellExec("sudo lsof -i :$sshPort -nP | grep -v root | grep ESTABLISHED");

        if (!empty($output)) {
            $usersList      = preg_split("/\r\n|\n|\r/", $output);
            $validIpTypes   = ["http", "https", "ssh", $sshPort];
            $invlidUsers    = ["sshd", "SSHD"];

            foreach ($usersList as $user) {
                if (preg_match('/->([^ ]+) /', $user, $matches)) {
                    $user       = preg_replace("/\\s+/", " ", $user);
                    $userArr    = [];
                    if (strpos($user, ":AAAA") !== false) {
                        $userArr = explode(":", $user);
                    } else {
                        $userArr = explode(" ", $user);
                    }
                    if (count($userArr) == 10) {
                        $pid        = $userArr[1];
                        $username   = $userArr[2];
                        $ipVersion  = $userArr[4];
                        
                        if (!in_array($username, $invlidUsers)) {

                            $ipText         = $userArr[8];
                            $ipParts        = explode("->", $ipText);
                            $ipLeftParts    = $ipParts[0];
                            $ipRightParts   = $ipParts[1];

                            $userIp         = "";
                            $connType       = "";

                            if ($ipVersion == "IPv4") {
                                $connType       = explode(":", $ipLeftParts)[1];
                                $userIp         = explode(':', $ipRightParts)[0];
                            } else {
                                $ipv6Pattern = '/\[([a-fA-F0-9:]+)\]:[a-zA-Z0-9]+/';
                                if (preg_match($ipv6Pattern, $ipRightParts, $matches)) {
                                    $userIp     = $matches[1];
                                    $connType   = "https";
                                }
                            }

                            if (in_array($connType, $validIpTypes)) {
                                $userData = [
                                    "ip"        => $userIp,
                                    "pid"       => $pid
                                ];
                                $onlineUsers[$username][] = $userData;
                            }
                        }
                    }
                }
            }
        }

        return $onlineUsers;
    }

    public static function ramData()
    {
        $result = [
            "total"         => 0,
            "free"          => 0,
            "available"     => 0,
            "usage_percent" => 0,
            "usage_color"   => "",
            "usage_text_color" => "",
        ];

        $info = @file_get_contents('/proc/meminfo');
        if ($info && preg_match('/MemTotal:\s+(\d+)/', $info, $t) && preg_match('/MemAvailable:\s+(\d+)/', $info, $a) && $t[1] > 0) {
            $total     = (int) $t[1] * 1024;
            $available = (int) $a[1] * 1024;
            $used      = $total - $available;
            $usagePercent = round(($used / $total) * 100);

            $result["total"]            = convertToPrettyUnit($total);
            $result["used"]             = convertToPrettyUnit($used);
            $result["available"]        = convertToPrettyUnit($available);
            $result["usage_percent"]    = $usagePercent;
            $result["usage_color"]      = getUsageColor($usagePercent);
            $result["usage_text_color"] = getContrastTextColor($result["usage_color"]);
        }

        return $result;
    }

    public static function cpuData()
    {

        $result         = [];
        $totalCores     = self::cpuCores();
        $totalCores     = $totalCores ? $totalCores : 1;

        $loadAvg        = sys_getloadavg();

        $cpuLoadAvg     = ($loadAvg[0] / ($totalCores + 1)) * 100;
        $cpuLoadAvg     = round($cpuLoadAvg, 2);

        $result["totalCores"]       = $totalCores;
        $result["loadAvg"]          = $cpuLoadAvg;
        $result["name"]             = self::cpuName();
        $result["usage_color"]      = getUsageColor($cpuLoadAvg);
        $result["usage_text_color"] = getContrastTextColor($result["usage_color"]);

        return $result;
    }

    public static function cpuName()
    {
        $info = @file_get_contents('/proc/cpuinfo');
        if ($info && preg_match('/^model name\s*:\s*(.+)$/m', $info, $m)) {
            return trim($m[1]);
        }
        return "";
    }

    public static function cpuCores()
    {
        $info = @file_get_contents('/proc/cpuinfo');
        $n    = $info ? preg_match_all('/^processor\s*:/m', $info) : 0;
        return $n > 0 ? $n : 1;
    }

    public static function serverUptime()
    {
        $raw = @file_get_contents('/proc/uptime');
        if (!$raw) {
            return "";
        }
        $sec   = (int) floatval($raw);
        $days  = intdiv($sec, 86400);
        $hours = intdiv($sec % 86400, 3600);
        $mins  = intdiv($sec % 3600, 60);
        $parts = [];
        if ($days)  { $parts[] = $days . " روز"; }
        if ($hours) { $parts[] = $hours . " ساعت"; }
        $parts[] = $mins . " دقیقه";
        return " " . implode("، ", $parts);
    }

    public static function diskData()
    {
        $freeSpace  = disk_free_space('/');
        $totalSpace = disk_total_space('/');

        $usagePercent = round((1 - $freeSpace / $totalSpace) * 100);

        $color          = getUsageColor($usagePercent);
        $textColor      = getContrastTextColor($color);

        $result = [
            "free"              => convertToPrettyUnit($freeSpace),
            "total"             => convertToPrettyUnit($totalSpace),
            "usage_percent"     => $usagePercent,
            "usage_color"       => $color,
            "usage_text_color"  => $textColor
        ];

        return $result;
    }

    public static function serverTraffic()
    {
        $download   = self::traffixRx();
        $upload     = self::traffixTx();

        return [
            "download"  => convertToPrettyUnit($download),
            "upload"    => convertToPrettyUnit($upload),
            "total"     => convertToPrettyUnit($download + $upload),
        ];
    }

    /** total bytes received by the server's main network card since boot (tunnels and virtual interfaces excluded) */
    public static function traffixRx($convert = false)
    {
        $v = self::netBytes(0);
        return $convert ? convertToPrettyUnit($v) : $v;
    }


    /**
     * Interfaces that only re-count traffic the main network card already saw:
     * tunnels (GRE/IPIP/SIT), WireGuard, TUN/TAP (nightMan nm0, VPN daemons),
     * WARP, bridges, containers, loopback.
     */
    private static $virtualPrefixes = [
        'lo', 'wg', 'awg', 'tun', 'tap', 'gre', 'gretap', 'erspan', 'ip6gre',
        'ip6tnl', 'ipip', 'sit', 'veth', 'docker', 'br-', 'virbr', 'vnet',
        'nm', 'warp', 'cloudflarewarp', 'ifb', 'dummy', 'ppp', 'l2tp',
    ];

    /** interface that carries the IPv4 default route (lowest metric), or null */
    private static function defaultRouteIface()
    {
        $best = null;
        $lines = (array) @file('/proc/net/route', FILE_IGNORE_NEW_LINES);
        array_shift($lines);
        foreach ($lines as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (count($f) < 8 || $f[1] !== '00000000') {
                continue;
            }
            if (!(hexdec($f[3]) & 1)) {   // RTF_UP
                continue;
            }
            $metric = (int) $f[6];
            if ($best === null || $metric < $best[0]) {
                $best = [$metric, $f[0]];
            }
        }
        return $best ? $best[1] : null;
    }

    private static function isVirtualIface($name)
    {
        $name = strtolower($name);
        foreach (self::$virtualPrefixes as $p) {
            if (strpos($name, $p) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Real server traffic = the main network card only, so the number does not
     * depend on tunnels (GRE, nightMan, WireGuard, WARP ...) running on the
     * server: summing every interface counted each user byte once per layer.
     * Order: ROCKET_NET_IFACE env, the default-route interface, then the sum of
     * all non-virtual interfaces, then everything except loopback.
     */
    /** one counter (column of /proc/net/dev) of one interface, or null */
    private static function netRow($iface, $col)
    {
        foreach ((array) @file('/proc/net/dev', FILE_IGNORE_NEW_LINES) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            list($i, $rest) = explode(':', $line, 2);
            if (trim($i) === $iface) {
                $f = preg_split('/\s+/', trim($rest));
                return (isset($f[$col]) && is_numeric($f[$col])) ? (float) $f[$col] : null;
            }
        }
        return null;
    }

    private static function netBytes($col)
    {
        $rows = [];
        foreach ((array) @file('/proc/net/dev', FILE_IGNORE_NEW_LINES) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            list($iface, $rest) = explode(':', $line, 2);
            $iface = trim($iface);
            $f = preg_split('/\s+/', trim($rest));
            if (isset($f[$col]) && is_numeric($f[$col])) {
                $rows[$iface] = (float) $f[$col];
            }
        }

        $forced = trim((string) getenv('ROCKET_NET_IFACE'));

        // Users arriving over GRE tunnels from a relay: the main card carries every user byte twice
        // (internet side + tunnel side), so RX ~ TX and the download/upload split is lost. Measure the
        // tunnels from the users' side instead: download = tunnel TX (col 8), upload = tunnel RX (col 0).
        if ($forced === '') {
            $g = 0.0;
            $n = 0;
            foreach ($rows as $name => $v) {
                $t = @file_get_contents('/sys/class/net/' . $name . '/type');
                if ($t !== false && trim($t) === '778') {   // ARPHRD_IPGRE
                    $other = self::netRow($name, $col === 0 ? 8 : 0);
                    if ($other !== null) {
                        $g += $other;
                        $n++;
                    }
                }
            }
            if ($n > 0) {
                return $g;
            }
        }

        foreach ([$forced, self::defaultRouteIface()] as $name) {
            if ($name !== '' && $name !== null && isset($rows[$name])) {
                return $rows[$name];
            }
        }

        $sum = 0.0;
        $found = false;
        foreach ($rows as $name => $v) {
            if (!self::isVirtualIface($name)) {
                $sum += $v;
                $found = true;
            }
        }
        if ($found) {
            return $sum;
        }
        // nothing recognised: old behaviour (everything but loopback)
        $sum = 0.0;
        foreach ($rows as $name => $v) {
            if ($name !== 'lo') {
                $sum += $v;
            }
        }
        return $sum;
    }

    public static function traffixTx($convert = false)
    {
        $v = self::netBytes(8);
        return $convert ? convertToPrettyUnit($v) : $v;
    }

    public static function killUsers($pids = [])
    {
        foreach ($pids as $pid) {
            self::killUser($pid);
        }
    }

    public static function killUser($pid)
    {
        $np = \App\Libraries\Nodes::parsePid($pid);
        if ($np) {
            $node = \App\Libraries\Nodes::find($np[0]);
            if ($node) {
                \App\Libraries\Nodes::killPids($node, [$np[1]]);
            }
            return;
        }
        $pid = (int) $pid;
        if ($pid > 1) {
            self::shellExec("sudo kill -9 {$pid}");
        }
    }

    /** account names and passwords reach the shell: refuse anything unusual */
    private static function safeName($username)
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', (string) $username)) {
            throw new \InvalidArgumentException("invalid username");
        }
        return $username;
    }

    private static function passwordCommand($username, $password)
    {
        $password = (string) $password;
        if ($password === '' || preg_match('/[\r\n\0]/', $password)) {
            throw new \InvalidArgumentException("invalid password");
        }
        // quoted here-doc: nothing inside is expanded by the shell
        return "sudo passwd $username <<'ROCKET_PW_END'\n$password\n$password\nROCKET_PW_END";
    }

    public static function createMysqlBackup($filePath = "")
    {
        $dbUsername = getenv("DB_USERNAME");
        $dbPassword = getenv("DB_PASSWORD");
        $dbName     = getenv("DB_DATABASE");

        // --single-transaction: a consistent copy while the panel keeps working
        self::shellExec("mysqldump -u '$dbUsername' --password='$dbPassword' --single-transaction --skip-lock-tables $dbName > '$filePath' 2>/dev/null");
    }

    /** a finished mysqldump ends with "-- Dump completed"; a cut-off file must never be trusted */
    public static function isCompleteDump($filePath)
    {
        if (!is_file($filePath) || filesize($filePath) < 200) {
            return false;
        }
        $fh = fopen($filePath, 'rb');
        fseek($fh, max(0, filesize($filePath) - 400));
        $tail = (string) fread($fh, 400);
        fclose($fh);
        return strpos($tail, '-- Dump completed') !== false;
    }

    public static function restoreMysqlBackup($filePath = "")
    {

        $dbUsername = getenv("DB_USERNAME");
        $dbPassword = getenv("DB_PASSWORD");
        $dbName     = getenv("DB_DATABASE");

        $out = self::shellExec("mysql -u '$dbUsername' --password='$dbPassword' $dbName < '$filePath' 2>&1; echo \"__EXIT:\$?\"");
        return is_string($out) && strpos($out, '__EXIT:0') !== false;
    }

    /**
     * Established SSH client sockets with the kernel's byte counters.
     * Returns a list of ["peer" => "ip:port", "pids" => [..], "acked" => bytes sent to the client, "recv" => bytes from it],
     * or null when ss cannot be run.
     */
    public static function connectionCounters($port)
    {
        $port = (int) $port;
        $text = self::shellExec("sudo ss -H -tinp state established '( sport = :$port )' 2>/dev/null");
        if (!is_string($text) || $text === '') {
            return null;
        }
        return self::parseCounters($text);
    }

    public static function parseCounters($text)
    {
        $result = [];
        $cur    = null;
        foreach (preg_split("/\r\n|\n|\r/", (string) $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if ($line[0] !== ' ' && $line[0] !== "\t") {
                // header line of one socket: ... local peer users:(("sshd",pid=1,fd=4),...)
                $cur = null;
                $pos = strpos($line, 'users:');
                if ($pos !== false && preg_match_all('/pid=(\d+)/', $line, $m)) {
                    $cols = preg_split('/\s+/', trim(substr($line, 0, $pos)));
                    $peer = end($cols);
                    if ($peer !== false && strpos($peer, ':') !== false) {
                        $cur = ["peer" => $peer, "pids" => array_values(array_unique($m[1])), "acked" => 0, "recv" => 0];
                    }
                }
                continue;
            }
            if ($cur !== null) {
                if (preg_match('/bytes_acked:(\d+)/', $line, $x)) {
                    $cur["acked"] = (float) $x[1];
                }
                if (preg_match('/bytes_received:(\d+)/', $line, $y)) {
                    $cur["recv"] = (float) $y[1];
                }
                $result[] = $cur;
                $cur = null;
            }
        }
        return $result;
    }

    /** accounts that live on a node are handled by that node's agent; everything else stays on this server */
    public static function createUser($username, $password)
    {
        $node = \App\Libraries\Nodes::nodeFor($username);
        if ($node) {
            self::safeName($username);
            \App\Libraries\Nodes::userCreate($node, $username, $password);   // throws when the node cannot be reached
            return;
        }
        self::localCreateUser($username, $password);
    }

    public static function localCreateUser($username, $password)
    {
        self::safeName($username);
        $addUserCommand = "sudo adduser $username --force-badname --shell /usr/sbin/nologin &";
        $setPasswordCommand = self::passwordCommand($username, $password);
        // a leftover group with the same name (an earlier half-made account) makes adduser refuse: join that group instead
        $retryCommand = "grep -q '^{$username}:' /etc/passwd || sudo adduser $username --force-badname --ingroup $username --shell /usr/sbin/nologin --disabled-password --gecos '' </dev/null";
        $fullCommand = "$addUserCommand\nwait\n$retryCommand\n$setPasswordCommand";

        self::shellExec($fullCommand);
    }

    public static function updateUserPassword($username, $password)
    {
        $node = \App\Libraries\Nodes::nodeFor($username);
        if ($node) {
            self::safeName($username);
            \App\Libraries\Nodes::userPassword($node, $username, $password);
            return;
        }
        self::localUpdateUserPassword($username, $password);
    }

    public static function localUpdateUserPassword($username, $password)
    {
        self::safeName($username);
        $setPasswordCommand = self::passwordCommand($username, $password);
        self::shellExec($setPasswordCommand);
        self::localUserKill($username);
    }

    /** does this account exist on the server? (reads /etc/passwd itself, never a cached answer) */
    public static function userExists($username)
    {
        $prefix = $username . ":";
        $fh = @fopen("/etc/passwd", "r");
        if (!$fh) {
            return function_exists('posix_getpwnam') && posix_getpwnam($username) !== false;
        }
        $found = false;
        while (($line = fgets($fh)) !== false) {
            if (strpos($line, $prefix) === 0) {
                $found = true;
                break;
            }
        }
        fclose($fh);
        return $found;
    }

    public static function deleteUser($username, $permanentDel = true)
    {
        $node = \App\Libraries\Nodes::nodeFor($username);
        if ($node) {
            self::safeName($username);
            \App\Libraries\Nodes::userDelete($node, $username);
            return;
        }
        self::localDeleteUser($username, $permanentDel);
    }

    public static function localDeleteUser($username, $permanentDel = true)
    {
        self::safeName($username);
        // an expired / never-created account has no server user: skip the useless sudo calls
        if (!self::userExists($username)) {
            return;
        }
        // lock the password first: if `userdel` still fails below, the old password stops working
        // at once (the next createUser sets a fresh password, which unlocks the name again)
        self::shellExec("sudo passwd -l {$username}");
        // kill, delete, and make sure it is really gone: `userdel` refuses while a process of the
        // account is still dying, and an account left behind could simply log in again
        for ($try = 0; $try < 3; $try++) {
            self::localUserKill($username);
            self::shellExec($try === 0 ? "sudo userdel -r {$username}" : "sudo userdel -f -r {$username}");
            if (isDevMode() || !self::userExists($username)) {
                self::pendingRemove($username);
                return;
            }
            usleep(700000);
        }
        // not gone: remember the name so the cron keeps retrying (the database row is already deleted,
        // so nothing else would ever look at this server user again)
        self::pendingAdd($username);
        @error_log("deleteUser: {$username} is still on the server after 3 tries");
    }

    /**
     * server users that could not be removed when their account was deleted; the cron retries them.
     * Only names written here are ever removed by the retry, never a system user.
     */
    private static function pendingFile()
    {
        return PATH_STORAGE . DS . "pending_userdel.txt";
    }

    private static function pendingEdit($change)
    {
        $fh = @fopen(self::pendingFile(), "c+");
        if (!$fh) {
            return [];
        }
        flock($fh, LOCK_EX);
        $list = [];
        foreach (preg_split("/\r\n|\n|\r/", (string) stream_get_contents($fh)) as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/', $line)) {
                $list[$line] = $line;
            }
        }
        $before = array_keys($list);
        $list   = $change($list);
        if (array_keys($list) !== $before) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $list ? implode("\n", array_keys($list)) . "\n" : "");
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return array_keys($list);
    }

    public static function pendingList()
    {
        if (!is_file(self::pendingFile())) {
            return [];
        }
        return self::pendingEdit(function ($list) {
            return $list;
        });
    }

    public static function pendingAdd($username)
    {
        self::safeName($username);
        self::pendingEdit(function ($list) use ($username) {
            $list[$username] = $username;
            return $list;
        });
    }

    public static function pendingRemove($username)
    {
        if (!is_file(self::pendingFile())) {
            return;
        }
        self::pendingEdit(function ($list) use ($username) {
            unset($list[$username]);
            return $list;
        });
    }

    /**
     * a name left over from a deleted account whose `userdel` failed earlier: remove it now so the
     * name can be used again. Names that are not on the retry list are never touched.
     */
    public static function clearLeftover($username)
    {
        self::safeName($username);
        if (!in_array($username, self::pendingList(), true)) {
            return false;
        }
        self::localDeleteUser($username);
        return !self::userExists($username);
    }

    public static function userKill($username)
    {
        $node = \App\Libraries\Nodes::nodeFor($username);
        if ($node) {
            \App\Libraries\Nodes::userKill($node, $username);
            return;
        }
        self::localUserKill($username);
    }

    public static function localUserKill($username)
    {
        self::shellExec("sudo killall -u {$username}");
        self::shellExec("sudo pkill -u {$username}");
        self::shellExec("sudo timeout 10 pkill -u {$username}");
        self::shellExec("sudo timeout 10 killall -u {$username}");
    }

    public static function activateUser($username, $password)
    {
        self::createUser($username, $password);
    }

    public static function deactivateUser($username)
    {
        self::deleteUser($username);
    }

    public static function disableMultiUser($username, $users = [], $limitUsers = 1)
    {
        // sessions of a node account: the same rule, the kill goes to the node
        $first = reset($users);
        if ($first && \App\Libraries\Nodes::parsePid(isset($first["pid"]) ? $first["pid"] : null)) {
            $byNode = [];
            foreach ((array) $users as $u) {
                $np = \App\Libraries\Nodes::parsePid(isset($u["pid"]) ? $u["pid"] : null);
                if ($np && $np[1] > 1) {
                    $byNode[$np[0]][$np[1]] = $np[1];
                }
            }
            foreach ($byNode as $nid => $list) {
                sort($list, SORT_NUMERIC);
                $extra = array_slice($list, max(1, intval($limitUsers)));
                $node  = \App\Libraries\Nodes::find($nid);
                if ($extra && $node) {
                    \App\Libraries\Nodes::killPids($node, $extra);
                }
            }
            return;
        }
        // Keep the oldest connections (up to the limit) and kill only the extra ones
        $pids = [];
        foreach ((array) $users as $u) {
            $pid = intval($u["pid"] ?? 0);
            if ($pid > 1) {
                $pids[$pid] = $pid;
            }
        }

        $limitUsers = max(1, intval($limitUsers));
        if (count($pids) <= $limitUsers) {
            if (empty($pids)) {
                self::userKill($username);
            }
            return;
        }

        sort($pids, SORT_NUMERIC);
        $extra = array_slice($pids, $limitUsers);
        foreach ($extra as $pid) {
            self::shellExec("sudo kill -9 {$pid}");
        }
    }

    private static function validPort($port)
    {
        return ctype_digit((string) $port) && (int) $port >= 1 && (int) $port <= 65535;
    }

    /**
     * The "SSH port in the config" setting is the port written into customers' links (PORT_SSH).
     * It only changes that number; moving sshd itself is updateSshdPort().
     */
    public static function updateSshPort($newPort)
    {
        if (!self::validPort($newPort)) {
            return;
        }
        $newPort = (int) $newPort;
        if ($newPort === (int) getenv("PORT_SSH")) {
            return;
        }
        $command = "sudo sed -i 's/^PORT_SSH=[0-9]*/PORT_SSH=$newPort/' /var/www/html/panel/.env";
        self::shellExec($command);
    }

    /**
     * Moves the real sshd to $newPort with the root helper (checks the port is free, tests the sshd config,
     * keeps a stunnel that points at sshd in step, rolls back when sshd does not come up).
     * Returns null on success or a Persian error message.
     */
    public static function updateSshdPort($newPort)
    {
        if (!self::validPort($newPort)) {
            return "پورت SSH سرور معتبر نیست";
        }
        $newPort = (int) $newPort;
        if ($newPort === self::sshdPort() || isDevMode()) {
            return null;
        }
        $out = (string) self::shellExec("sudo -n /usr/local/sbin/rocket-sshport $newPort 2>&1; echo __RC:\$?");
        @unlink(PATH_STORAGE . DS . "sshd_port.json");
        if (preg_match('/__RC:(\d+)\s*$/', $out, $m) && (int) $m[1] === 0) {
            self::shellExec("sudo sed -i 's/^PORT_SSH_LOCAL=[0-9]*/PORT_SSH_LOCAL=$newPort/' /var/www/html/panel/.env");
            return null;
        }
        $rc = isset($m[1]) ? (int) $m[1] : -1;
        $why = [
            3  => "این پورت را برنامه‌ی دیگری گرفته است",
            4  => "تست تنظیمات sshd ردشد و تغییری اعمال نشد",
            5  => "sshd روی پورت جدید بالا نیامد و به پورت قبلی برگشت",
            -1 => "اسکریپت تغییر پورت پیدا نشد؛ یک بار «بروزرسانی پنل» را بزنید",
        ];
        return "پورت SSH سرور عوض نشد: " . (isset($why[$rc]) ? $why[$rc] : "خطای ناشناخته ($rc)") . " (سایر تنظیمات ذخیره شد)";
    }


    public static function updateUdpPort($newPort)
    {
        if (!self::validPort($newPort)) {
            return;
        }
        $newPort = (int) $newPort;
        $command = "sudo sed -E -i 's/(127.0.0.1:[0-9]+)/127.0.0.1:$newPort/' /etc/systemd/system/videocall.service";
        self::shellExec($command);

        $command = "sudo sed -i 's/PORT_UDP=[0-9]*/PORT_UDP=$newPort/' /var/www/html/panel/.env";
        self::shellExec($command);

        $command = "sudo systemctl daemon-reload";
        self::shellExec($command);

        $command = "sudo systemctl restart videocall";
        self::shellExec($command);
    }


    public static function updateConnectedText($text)
    {
        $filePath = PATH  . DS . "banner.txt";
        // written by PHP itself: the text never reaches a shell command line
        @file_put_contents($filePath, (string) $text . "\n");

        $filePath = preg_quote($filePath, '/');
        $command = "sudo sed -i 's/^\(Banner\s*\).*$/\\1$filePath/' /etc/ssh/sshd_config";
        self::shellExec($command);
    }

    public static function updateDomainUrl($newUrl)
    {
        // The cron loop keeps calling the panel on 127.0.0.1 (always reachable, no DNS / CDN / TLS in the way);
        // the domain is only used for links shown to users, so nothing needs rewriting here.
    }

    public static function rebootServer()
    {
        $command = 'sudo systemctl reboot';
        self::shellExec($command);
    }


    public static function updateFakeUrl($newSite)
    {
        $phpFilePath = "/var/www/html/index.php"; // Replace with your PHP file path
        if (!preg_match('~^https?://[A-Za-z0-9._:/?=%+-]+$~', (string) $newSite)) {
            return;
        }

        // Prepare the sed command with sudo to modify the PHP file
        $sedCommand = "sudo sed -i 's#\\\$site = \".*\";#\\\$site = \"$newSite\";#' $phpFilePath";
        self::shellExec($sedCommand);
    }


    private static function shellExec($command)
    {
        if (!isDevMode()) {
            return shell_exec($command);
        }

        return "";
    }
}
