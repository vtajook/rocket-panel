<?php

/**
 * By RocketAp
 * Github: https://github.com/rocket-ap
 */

namespace App\Models;

use \App\Libraries\UserShell;

class Traffics extends BaseModel
{

    protected $table        = 'traffics';
    protected $primaryKey   = 'id';
    protected $fillable     = ['username', 'download', 'upload', 'total', 'ctime', 'utime'];



    public function totalData()
    {

        $query = db($this->table)->select([
            db()::raw("SUM(download) as download"),
            db()::raw("SUM(upload) as upload"),
            db()::raw("SUM(total) as total"),
        ])->get();

        $row =  $query->first();

        $result = [
            "download" => 0,
            "upload" => 0,
            "total" => 0,
        ];

        if (!empty($row)) {
            $result["download"] = !empty($row->download) ? formatTraffice($row->download) : 0;
            $result["upload"] = !empty($row->upload) ? formatTraffice($row->upload) : 0;
            $result["total"] = !empty($row->upload) ? formatTraffice($row->total) : 0;
        }
        return  $result;
    }


    /* ---------- daily totals (all users together), for the dashboard's today / yesterday / month ---------- */

    private static $dailyReady = null;

    /** create the daily table once (a marker file keeps normal requests from asking the database) */
    public static function ensureDaily()
    {
        if (self::$dailyReady !== null) {
            return self::$dailyReady;
        }
        $marker = PATH_STORAGE . DS . "traffic_daily.ver";
        if (@file_get_contents($marker) === "1") {
            return self::$dailyReady = true;
        }
        try {
            db();
            $schema = \Illuminate\Database\Capsule\Manager::schema();
            if (!$schema->hasTable('traffic_daily')) {
                $schema->create('traffic_daily', function ($t) {
                    $t->integer('day')->primary();          // 20261201
                    $t->double('download')->default(0);     // MB
                    $t->double('upload')->default(0);       // MB
                });
            }
            @file_put_contents($marker, "1");
            return self::$dailyReady = true;
        } catch (\Throwable $e) {
            @error_log("traffic_daily: " . $e->getMessage());
            return self::$dailyReady = false;
        }
    }

    /** add MB to today's row (call inside the traffic batch) */
    public static function addDaily($dlMb, $ulMb, $now)
    {
        if (($dlMb + $ulMb) <= 0 || !self::ensureDaily()) {
            return;
        }
        $day = (int) date('Ymd', $now);
        $set = [
            "download" => new \Illuminate\Database\Query\Expression(sprintf("download + %.6F", $dlMb)),
            "upload"   => new \Illuminate\Database\Query\Expression(sprintf("upload + %.6F", $ulMb)),
        ];
        $n = db("traffic_daily")->where("day", $day)->update($set);
        if (!$n) {
            try {
                db("traffic_daily")->insert(["day" => $day, "download" => $dlMb, "upload" => $ulMb]);
            } catch (\Throwable $e) {
                db("traffic_daily")->where("day", $day)->update($set);
            }
        }
    }

    /** sums in MB for [from, to] (Ymd ints), both ends included */
    private function dailySum($from, $to)
    {
        $r = db("traffic_daily")->where("day", ">=", (int) $from)->where("day", "<=", (int) $to)
            ->selectRaw("COALESCE(SUM(download),0) as d, COALESCE(SUM(upload),0) as u")->first();
        return [(float) ($r->d ?? 0), (float) ($r->u ?? 0)];
    }

    /** total / today / yesterday / last 30 days for the dashboard, already formatted */
    public function usageSummary()
    {
        $fmt = function ($mb) {
            return formatTraffice($mb);
        };
        $out = ["today" => "0 MB", "yesterday" => "0 MB", "month" => "0 MB"];
        try {
            if (self::ensureDaily()) {
                $now = time();
                $t   = $this->dailySum(date('Ymd', $now), date('Ymd', $now));
                $y   = $this->dailySum(date('Ymd', $now - 86400), date('Ymd', $now - 86400));
                $m   = $this->dailySum(date('Ymd', $now - 29 * 86400), date('Ymd', $now));
                $out = [
                    "today"     => $fmt($t[0] + $t[1]),
                    "yesterday" => $fmt($y[0] + $y[1]),
                    "month"     => $fmt($m[0] + $m[1]),
                ];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    public function getUserTraffic($username)
    {
        $query = db($this->table)->where("username", $username)
            ->get();
        if ($query->count()) {
            return $query->first();
        }
        return false;
    }


    public function resetUserTraffic($username)
    {
        $this->where("username", $username)->update([
            'download' => 0,
            'upload' => 0,
            'total' => 0,
            'utime' => time()
        ]);
    }
}
