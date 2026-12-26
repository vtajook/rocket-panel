#!/usr/bin/env python3
"""Rocket node agent (Python stdlib only).

Runs as root on a node server. The Rocket master panel talks to it over HTTPS with the X-Api-Key header:
  - makes / deletes / re-passwords / kicks SSH accounts (only accounts it created itself)
  - counts traffic per account itself (kernel socket counters of the sshd connections) and reports cumulative totals
  - lists online sessions
  - applies the per-account speed limits (tc police per connection) that the master sends
"""
import hashlib
import hmac
import json
import os
import pwd
import re
import socket
import ssl
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

VERSION = "1.0.0"
CONF = os.environ.get("ROCKET_NODE_CONF", "/etc/rocket-node/config.json")
STATE_DIR = os.environ.get("ROCKET_NODE_STATE", "/var/lib/rocket-node")
NAME_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$")
MAX_LIMIT_CONNS = 4000

lock = threading.RLock()
cfg = {}
registry = {}            # username -> password (accounts this agent made)
totals = {}              # username -> [download, upload] cumulative bytes
online = {}              # username -> [{"ip":..., "pid":...}]
limits = {}              # username -> Mbit/s
conn_seen = {}           # "ip:port" -> (acked, recv)  last counters of a live connection
applied_sig = {}         # dev -> signature of the applied tc batch
live_conns = []          # [(user, ip, port)]
dirty = {"totals": False}
first_pass = {"v": True}   # after a restart the live connections only get a baseline (their old bytes were counted before)


# ---------------------------------------------------------------- helpers
def run(cmd, inp=None, timeout=30):
    try:
        p = subprocess.run(cmd, input=inp, capture_output=True, text=True, timeout=timeout)
        return p.returncode, (p.stdout or ""), (p.stderr or "")
    except Exception as e:  # noqa
        return 127, "", str(e)


def jload(path, default):
    try:
        with open(path, encoding="utf-8") as f:
            return json.load(f)
    except Exception:
        return default


def jsave(path, data):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f)
    os.replace(tmp, path)


def user_exists(u):
    try:
        pwd.getpwnam(u)
        return True
    except KeyError:
        return False


def sshd_port():
    p = int(cfg.get("sshd_port") or 0)
    if p:
        return p
    rc, out, _ = run(["ss", "-H", "-ltnp"])
    for line in out.splitlines():
        if '"sshd"' in line:
            m = re.search(r"\s\S*:(\d+)\s", line)
            if m:
                return int(m.group(1))
    return 22


# ---------------------------------------------------------------- accounts
def save_registry():
    jsave(os.path.join(STATE_DIR, "registry.json"), registry)


def kill_user(u):
    run(["pkill", "-KILL", "-u", u])


def set_password(u, p):
    rc, _, err = run(["chpasswd"], inp="%s:%s\n" % (u, p))
    if rc != 0:
        raise RuntimeError("chpasswd: " + err.strip()[:200])
    run(["passwd", "-u", u])


def create_user(u, p):
    if not NAME_RE.match(u):
        raise ValueError("bad username")
    if not p or "\n" in p:
        raise ValueError("bad password")
    with lock:
        if user_exists(u) and u not in registry:
            raise ValueError("user exists on the node and is not managed by Rocket")
        registry[u] = p                       # written first: a half-made account is still ours
        save_registry()
        totals.pop(u, None)                   # a new account starts counting from zero
        dirty["totals"] = True
    if not user_exists(u):
        rc, _, err = run(["adduser", u, "--force-badname", "--shell", "/usr/sbin/nologin", "--disabled-password", "--gecos", ""], inp="")
        if rc != 0 and not user_exists(u):
            rc, _, err = run(["adduser", u, "--force-badname", "--ingroup", u, "--shell", "/usr/sbin/nologin", "--disabled-password", "--gecos", ""], inp="")
        if not user_exists(u):
            with lock:
                registry.pop(u, None)
                save_registry()
            raise RuntimeError("adduser failed: " + err.strip()[:200])
    set_password(u, p)


def delete_user(u):
    with lock:
        if u not in registry:
            return
    if user_exists(u):
        run(["passwd", "-l", u])
        for i in range(3):
            kill_user(u)
            run(["userdel", "-r", u] if i == 0 else ["userdel", "-f", "-r", u])
            if not user_exists(u):
                break
            time.sleep(0.7)
        if user_exists(u):
            raise RuntimeError("user still exists after 3 tries")
    with lock:
        registry.pop(u, None)
        totals.pop(u, None)
        limits.pop(u, None)
        save_registry()
        dirty["totals"] = True


def sync_users(want, force=False):
    """want = {username: password}. Creates missing, fixes passwords, removes accounts the master no longer wants."""
    res = {"created": 0, "removed": 0, "passwords": 0, "errors": []}
    with lock:
        have = dict(registry)
    stale = [u for u in have if u not in want]
    if not force and len(have) >= 4 and len(stale) > len(have) * 0.5:
        res["errors"].append("refused: would delete %d of %d accounts (send force to override)" % (len(stale), len(have)))
        stale = []
    for u, p in want.items():
        try:
            if u not in have or not user_exists(u):
                create_user(u, p)
                res["created"] += 1
            elif have[u] != p:
                with lock:
                    registry[u] = p
                    save_registry()
                set_password(u, p)
                kill_user(u)
                res["passwords"] += 1
        except Exception as e:  # noqa
            res["errors"].append("%s: %s" % (u, e))
    for u in stale:
        try:
            delete_user(u)
            res["removed"] += 1
        except Exception as e:  # noqa
            res["errors"].append("%s: %s" % (u, e))
    return res


# ---------------------------------------------------------------- counting
def uid_name(pid):
    try:
        with open("/proc/%d/status" % pid) as f:
            m = re.search(r"^Uid:\s+(\d+)", f.read(), re.M)
        if not m:
            return None
        uid = int(m.group(1))
        if uid == 0:
            return "root"
        return pwd.getpwuid(uid).pw_name
    except Exception:
        return None


def read_connections():
    port = sshd_port()
    rc, out, _ = run(["ss", "-H", "-tinp", "state", "established", "( sport = :%d )" % port])
    if rc != 0:
        return None
    conns = []
    cur = None
    for line in out.splitlines():
        if not line.strip():
            continue
        if line[0] not in " \t":
            cur = None
            pos = line.find("users:")
            pids = re.findall(r"pid=(\d+)", line)
            if pos < 0 or not pids:
                continue
            cols = line[:pos].split()
            peer = cols[-1] if cols else ""
            if ":" not in peer:
                continue
            ip, _, pt = peer.rpartition(":")
            ip = ip.strip("[]")
            if ip.lower().startswith("::ffff:"):
                ip = ip[7:]
            cur = {"ip": ip, "port": pt, "pids": list(dict.fromkeys(int(x) for x in pids)), "acked": 0, "recv": 0}
            continue
        if cur is not None:
            m = re.search(r"bytes_acked:(\d+)", line)
            if m:
                cur["acked"] = int(m.group(1))
            m = re.search(r"bytes_received:(\d+)", line)
            if m:
                cur["recv"] = int(m.group(1))
            conns.append(cur)
            cur = None
    return conns


def count_once():
    conns = read_connections()
    if conns is None:
        return
    seen = {}
    on = {}
    live = []
    with lock:
        mine = set(registry)
        for c in conns:
            user = None
            pid_used = None
            for pid in c["pids"]:
                n = uid_name(pid)
                if n and n != "root" and n in mine:
                    user, pid_used = n, pid
                    break
            if user is None:
                continue                          # not matched yet: no baseline, counted in full once it is
            key = "%s:%s" % (c["ip"], c["port"])
            before = conn_seen.get(key, (0, 0))
            dl = c["acked"] - before[0]
            ul = c["recv"] - before[1]
            if dl < 0 or ul < 0:
                dl, ul = c["acked"], c["recv"]
            if first_pass["v"]:
                dl = ul = 0
            seen[key] = (c["acked"], c["recv"])
            if dl or ul:
                t = totals.setdefault(user, [0, 0])
                t[0] += dl
                t[1] += ul
                dirty["totals"] = True
            on.setdefault(user, []).append({"ip": c["ip"], "pid": pid_used})
            live.append((user, c["ip"], int(c["port"])))
        conn_seen.clear()
        conn_seen.update(seen)
        online.clear()
        online.update(on)
        live_conns[:] = live
        first_pass["v"] = False


# ---------------------------------------------------------------- speed limits
def police(mbit):
    burst = max(64, int(mbit * 1000 / 8 * 0.15))
    return "police rate %dkbit burst %dk mtu 64k drop" % (int(round(mbit * 1000)), burst)


def dev_for(ip, cache):
    if ip in cache:
        return cache[ip]
    dev = None
    rc, out, _ = run(["ip", "-o", "route", "get", ip])
    m = re.search(r"\bdev\s+(\S+)", out)
    if m and re.match(r"^[A-Za-z0-9_.:@-]{1,32}$", m.group(1)):
        dev = m.group(1)
    cache[ip] = dev
    return dev


def tc_lines(dev, conns, port):
    out = ["qdisc add dev %s clsact" % dev]
    for ip, pt, mbit in conns:
        pol = police(mbit)
        v6 = ":" in ip
        pr, m, net = ("ipv6", "ip6", "/128") if v6 else ("ip", "ip", "/32")
        if dev == "lo":
            out.append("filter add dev lo egress prio 10 protocol %s u32 match %s sport %d 0xffff match %s dport %d 0xffff %s" % (pr, m, port, m, pt, pol))
            out.append("filter add dev lo egress prio 10 protocol %s u32 match %s sport %d 0xffff match %s dport %d 0xffff %s" % (pr, m, pt, m, port, pol))
        else:
            out.append("filter add dev %s egress prio 10 protocol %s u32 match %s dst %s%s match %s dport %d 0xffff %s" % (dev, pr, m, ip, net, m, pt, pol))
            out.append("filter add dev %s ingress prio 10 protocol %s u32 match %s src %s%s match %s sport %d 0xffff %s" % (dev, pr, m, ip, net, m, pt, pol))
    return out


def apply_limits():
    with lock:
        lim = dict(limits)
        conns = list(live_conns)
    desired = {}
    cache = {}
    n = 0
    for user, ip, pt in conns:
        if user not in lim:
            continue
        n += 1
        if n > MAX_LIMIT_CONNS:
            break
        dev = dev_for(ip, cache)
        if dev:
            desired.setdefault(dev, []).append((ip, pt, float(lim[user])))
    port = sshd_port()
    for dev in set(list(desired) + list(applied_sig)):
        cs = sorted(desired.get(dev, []))
        lines = tc_lines(dev, cs, port) if cs else []
        sig = hashlib.sha1("\n".join(lines).encode()).hexdigest() if cs else ""
        if sig == "" and dev not in applied_sig:
            continue
        if sig and applied_sig.get(dev) == sig:
            continue
        run(["tc", "qdisc", "del", "dev", dev, "clsact"])
        if not cs:
            applied_sig.pop(dev, None)
            continue
        rc, out, err = run(["tc", "-force", "-batch", "-"], inp="\n".join(lines) + "\n")
        if rc == 0 and not (out + err).strip():
            applied_sig[dev] = sig
        else:
            applied_sig.pop(dev, None)
            sys.stderr.write("tc %s: %s\n" % (dev, (err or out).strip()[:300]))


def worker():
    last_save = 0.0
    last_limits = 0.0
    while True:
        t0 = time.time()
        try:
            count_once()
            if t0 - last_limits >= 5:
                last_limits = t0
                apply_limits()
            if dirty["totals"] and t0 - last_save >= 10:
                with lock:
                    snap = {u: list(v) for u, v in totals.items()}
                    dirty["totals"] = False
                jsave(os.path.join(STATE_DIR, "totals.json"), snap)
                last_save = t0
        except Exception as e:  # noqa
            sys.stderr.write("worker: %s\n" % e)
        time.sleep(max(0.2, 1.0 - (time.time() - t0)))


# ---------------------------------------------------------------- http
def cert_fp():
    try:
        pem = open(cfg["cert"]).read()
        der = ssl.PEM_cert_to_DER_cert(pem)
        return hashlib.sha1(der).hexdigest()
    except Exception:
        return ""


def health():
    load1 = os.getloadavg()[0]
    mem = 0
    try:
        m = {}
        for l in open("/proc/meminfo"):
            k, v = l.split(":", 1)
            m[k] = int(v.split()[0])
        mem = round(100 - 100.0 * m["MemAvailable"] / m["MemTotal"], 1)
    except Exception:
        pass
    with lock:
        n_on = sum(len(v) for v in online.values())
        n_users = len(registry)
    return {"ok": True, "version": VERSION, "host": socket.gethostname(), "fp": cert_fp(), "load1": round(load1, 2),
            "mem_pct": mem, "online": n_on, "users": n_users, "sshd_port": sshd_port()}


class Handler(BaseHTTPRequestHandler):
    server_version = "RocketNode"
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    def _send(self, code, obj):
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _auth(self):
        key = self.headers.get("X-Api-Key", "")
        return bool(key) and hmac.compare_digest(key.encode(), str(cfg.get("api_key", "")).encode())

    def _body(self):
        n = int(self.headers.get("Content-Length") or 0)
        if n > 20 * 1024 * 1024:
            raise ValueError("body too large")
        raw = self.rfile.read(n) if n else b""
        return json.loads(raw.decode() or "{}")

    def do_GET(self):
        if not self._auth():
            return self._send(401, {"ok": False, "error": "unauthorized"})
        path = self.path.split("?")[0]
        if path == "/api/health":
            return self._send(200, health())
        if path == "/api/usage":
            with lock:
                users = {u: [int(v[0]), int(v[1])] for u, v in totals.items() if u in registry}
                on = {u: list(v) for u, v in online.items()}
            return self._send(200, {"ok": True, "users": users, "online": on, "ts": int(time.time())})
        return self._send(404, {"ok": False, "error": "not found"})

    def do_POST(self):
        if not self._auth():
            return self._send(401, {"ok": False, "error": "unauthorized"})
        path = self.path.split("?")[0]
        try:
            d = self._body()
            if path == "/api/user/create":
                create_user(str(d.get("u", "")), str(d.get("p", "")))
                return self._send(200, {"ok": True})
            if path == "/api/user/password":
                u, p = str(d.get("u", "")), str(d.get("p", ""))
                with lock:
                    if u not in registry:
                        return self._send(404, {"ok": False, "error": "unknown user"})
                    registry[u] = p
                    save_registry()
                set_password(u, p)
                kill_user(u)
                return self._send(200, {"ok": True})
            if path == "/api/user/delete":
                delete_user(str(d.get("u", "")))
                return self._send(200, {"ok": True})
            if path == "/api/user/kill":
                u = str(d.get("u", ""))
                with lock:
                    ok = u in registry
                if ok:
                    kill_user(u)
                return self._send(200, {"ok": True})
            if path == "/api/kill":
                n = 0
                for pid in d.get("pids", [])[:200]:
                    pid = int(pid)
                    name = uid_name(pid)
                    with lock:
                        mine = name in registry
                    try:
                        comm = open("/proc/%d/comm" % pid).read().strip()
                    except Exception:
                        continue
                    if mine and comm == "sshd":
                        try:
                            os.kill(pid, 9)
                            n += 1
                        except Exception:
                            pass
                return self._send(200, {"ok": True, "killed": n})
            if path == "/api/users/sync":
                want = {}
                for it in d.get("users", []):
                    u, p = str(it.get("u", "")), str(it.get("p", ""))
                    if NAME_RE.match(u) and p:
                        want[u] = p
                res = sync_users(want, bool(d.get("force")))
                return self._send(200, dict(res, ok=True))
            if path == "/api/limits":
                new = {}
                for u, v in (d.get("users") or {}).items():
                    try:
                        f = float(v)
                    except Exception:
                        continue
                    if f > 0 and u in registry:
                        new[u] = f
                with lock:
                    limits.clear()
                    limits.update(new)
                return self._send(200, {"ok": True, "count": len(new)})
        except (ValueError, RuntimeError) as e:
            return self._send(400, {"ok": False, "error": str(e)})
        except Exception as e:  # noqa
            return self._send(500, {"ok": False, "error": "internal: %s" % e})
        return self._send(404, {"ok": False, "error": "not found"})


def main():
    global cfg
    cfg = jload(CONF, {})
    if not cfg.get("api_key") or len(cfg["api_key"]) < 16:
        sys.exit("config missing api_key: " + CONF)
    os.makedirs(STATE_DIR, exist_ok=True)
    registry.update(jload(os.path.join(STATE_DIR, "registry.json"), {}))
    totals.update({u: v for u, v in jload(os.path.join(STATE_DIR, "totals.json"), {}).items()})
    threading.Thread(target=worker, daemon=True).start()
    srv = ThreadingHTTPServer((cfg.get("listen", "0.0.0.0"), int(cfg.get("port", 8444))), Handler)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    ctx.load_cert_chain(cfg["cert"], cfg["key"])
    srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
    srv.serve_forever()


if __name__ == "__main__":
    main()
