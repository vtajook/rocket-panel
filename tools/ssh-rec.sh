#!/bin/bash
# ssh-rec: records WHY SSH connections die on a busy SSH server (many users, one sshd port), so the cause can be read
# from numbers instead of guessed. It only observes; it never touches users' traffic.
#
#   bash ssh-rec.sh [PORT] [--watch IP[,IP]] [--no-verbose]   install + start recording (PORT is auto-detected if omitted)
#   bash ssh-rec.sh --report [HOURS]                          compact summary to paste back (default: everything recorded)
#   bash ssh-rec.sh --watch IP[,IP]|off                       follow these client IPs in full detail (your own phone's IP)
#   bash ssh-rec.sh --find                                    list client IPs that appear during the next 40 seconds
#   bash ssh-rec.sh --status                                  what is running and how big the logs are
#   bash ssh-rec.sh --stop                                    stop recording (data stays, --report still works)
#   bash ssh-rec.sh --remove                                  undo everything, delete the data, restore sshd LogLevel
#
# What is recorded:
#   1. every user (tcpdump, SYN/FIN/RST packets only): who closed each connection first (client FIN / client RST /
#      server FIN / server RST), its lifetime, and the IP TTL of the closing packet (a forged RST from a middlebox
#      usually has a different TTL than the real client's SYN)
#   2. watched IPs (tcpdump, all packets, summarized): packets before the end, throughput every 5 s, retransmits,
#      zero-window, and "stall" events (server keeps sending, client silent for 15 s)
#   3. every 2 s from ss: all connections' TCP state (rtt, retrans, unacked, last ack...), how each connection left
#      ESTABLISHED, how many are stuck at the same moment
#   4. every 10 s: kernel TCP counters (retransmits, timeouts, resets sent, aborts), load, conntrack
#   5. sshd at LogLevel VERBOSE (disconnect reasons); the report also counts "error: connect_to" destinations
set -u

LIB=/usr/local/lib/ssh-rec
DATA=/var/lib/ssh-rec
ETC=/etc/ssh-rec
SSHD_DROP=/etc/ssh/sshd_config.d/00-00-ssh-rec.conf   # sorts before other drop-ins (first value wins), e.g. 00-rocket-lite.conf
say() { printf '%s\n' "$*"; }
die() { say "ERROR: $*"; exit 1; }

write_cap() {
    cat > "$LIB/cap.py" <<'PYEOF'
#!/usr/bin/env python3
# ssh-rec capture sink: reads `tcpdump -l -nn -tt -v` text on stdin and writes compact JSON events.
#   flags mode: one event per connection end (who sent the first FIN/RST, lifetime, TTLs)
#   watch mode: per-flow detail for watched client IPs (last packets, throughput timeline, retransmits, stalls)
import collections, json, os, re, select, sys, time

MODE, PORT, OUT = sys.argv[1], int(sys.argv[2]), sys.argv[3]
MAXB = int(sys.argv[4]) if len(sys.argv) > 4 else 40 * 1024 * 1024
STALL_S, IDLE_S = 15.0, 300.0

RE_TS = re.compile(r'^(\d+\.\d+)')
RE_TTL = re.compile(r'\b(?:ttl|hlim) (\d+)')
RE_AD = re.compile(r'(\S+) > (\S+): Flags \[([^\]]*)\]')
RE_SEQ = re.compile(r'\bseq (\d+)(?::(\d+))?')
RE_WIN = re.compile(r'\bwin (\d+)')
RE_LEN = re.compile(r'\blength (\d+)\s*$')


def parse(rec):
    m = RE_TS.match(rec)
    a = RE_AD.search(rec)
    if not m or not a:
        return None
    src, dst, fl = a.groups()
    sa, _, sp = src.rpartition('.')
    da, _, dp = dst.rpartition('.')
    try:
        sp, dp = int(sp), int(dp)
    except ValueError:
        return None
    if dp == PORT:
        d, cli, cp = 'c', sa, sp
    elif sp == PORT:
        d, cli, cp = 's', da, dp
    else:
        return None
    ttl = RE_TTL.search(rec)
    sq = RE_SEQ.search(rec)
    wn = RE_WIN.search(rec)
    ln = RE_LEN.search(rec)
    seq = int(sq.group(1)) if sq else None
    return {'t': float(m.group(1)), 'd': d, 'k': '%s.%d' % (cli, cp), 'fl': fl,
            'ttl': int(ttl.group(1)) if ttl else None, 'seq': seq,
            'end': (int(sq.group(2)) if sq and sq.group(2) else None),
            'win': int(wn.group(1)) if wn else None, 'len': int(ln.group(1)) if ln else 0}


class Out:
    def __init__(self, path):
        self.path = path
        self.f = open(path, 'a')
        self.n = 0

    def write(self, o):
        self.f.write(json.dumps(o, separators=(',', ':')) + '\n')
        self.f.flush()
        self.n += 1
        if self.n % 200 == 0 and os.fstat(self.f.fileno()).st_size > MAXB:
            self.f.close()
            os.replace(self.path, self.path + '.1')
            self.f = open(self.path, 'a')


out = Out(OUT)
flows = {}


def is_syn(fl):
    return 'S' in fl and '.' not in fl


# ---------------- flags mode ----------------
def on_flags(p):
    k, fl = p['k'], p['fl']
    st = flows.get(k)
    if p['d'] == 'c' and is_syn(fl):
        if st is None or st['end'] is not None or st['syn_t'] is None or p['t'] - st['syn_t'] > 30:
            flows[k] = {'syn_t': p['t'], 'syn_ttl': p['ttl'], 'end': None, 'wall': time.time()}
        return
    if 'F' in fl or 'R' in fl:
        if st is None:
            st = flows[k] = {'syn_t': None, 'syn_ttl': None, 'end': None, 'wall': time.time()}
        if st['end'] is not None:
            return
        how = ('cli_' if p['d'] == 'c' else 'srv_') + ('rst' if 'R' in fl else 'fin')
        st['end'] = p['t']
        st['wall'] = time.time()
        out.write({'ev': 'end', 'k': k, 't': p['t'], 't0': st['syn_t'],
                   'life': round(p['t'] - st['syn_t'], 2) if st['syn_t'] else None, 'how': how,
                   'ttl_syn': st['syn_ttl'], 'ttl_end': p['ttl'] if p['d'] == 'c' else None})


# ---------------- watch mode ----------------
class Flow:
    def __init__(self, p):
        now = time.time()
        self.t0 = p['t']
        self.pk = {'c': 0, 's': 0}
        self.by = {'c': 0, 's': 0}
        self.rtx = {'c': 0, 's': 0}
        self.mx = {'c': 0, 's': 0}
        self.zw = 0
        self.ttl_syn = None
        self.ttl_last = None
        self.has_syn = False
        self.dq = collections.deque(maxlen=40)
        self.tl = {}
        self.lc = now
        self.ls = None
        self.last_wall = now
        self.stalled = False
        self.stall_t = 0
        self.ended = False
        self.end_wall = 0


def tl_tail(f, n=24):
    ks = sorted(f.tl)[-n:]
    return [[k, f.tl[k][0], f.tl[k][1]] for k in ks]


def summary(f, k, ev, how, t, ttl_end=None):
    return {'ev': ev, 'k': k, 't': t, 't0': f.t0, 'dur': round(t - f.t0, 2), 'how': how, 'syn': f.has_syn,
            'pc': f.pk['c'], 'ps': f.pk['s'], 'bc': f.by['c'], 'bs': f.by['s'], 'rc': f.rtx['c'], 'rs': f.rtx['s'],
            'zw': f.zw, 'ttl': [f.ttl_syn, f.ttl_last, ttl_end], 'tl': tl_tail(f), 'last': list(f.dq)}


def on_watch(p):
    k, fl, d = p['k'], p['fl'], p['d']
    f = flows.get(k)
    if d == 'c' and is_syn(fl):
        if f is None or f.ended or p['t'] - f.t0 > 30 or not f.has_syn:
            f = flows[k] = Flow(p)
        f.has_syn = True
        f.ttl_syn = p['ttl']
    if f is None:
        f = flows[k] = Flow(p)
    if f.ended:
        return
    now = time.time()
    f.last_wall = now
    ln = p['len']
    f.pk[d] += 1
    f.by[d] += ln
    if ln > 0 and p['seq'] is not None:
        end = p['end'] if p['end'] else p['seq'] + ln
        if end <= f.mx[d]:
            f.rtx[d] += 1
        else:
            f.mx[d] = end
    if d == 'c':
        f.ttl_last = p['ttl']
        if p['win'] == 0 and 'R' not in fl:
            f.zw += 1
        f.lc = now
        if f.stalled:
            f.stalled = False
            out.write({'ev': 'resume', 'k': k, 't': p['t'], 'gap': round(now - f.stall_t, 1)})
    else:
        f.ls = now
    b = int((p['t'] - f.t0) // 5)
    cell = f.tl.setdefault(b, [0, 0])
    cell[0 if d == 'c' else 1] += ln
    f.dq.append([round(p['t'] - f.t0, 3), d, fl, p['seq'], ln, p['win'], p['ttl']])
    if 'F' in fl or 'R' in fl:
        how = ('cli_' if d == 'c' else 'srv_') + ('rst' if 'R' in fl else 'fin')
        out.write(summary(f, k, 'end', how, p['t'], p['ttl'] if d == 'c' else None))
        f.ended = True
        f.end_wall = now


def sweep(now):
    if MODE == 'flags':
        for k, st in list(flows.items()):
            if (st['end'] is not None and now - st['wall'] > 120) or now - st['wall'] > 6 * 3600:
                del flows[k]
        return
    for k, f in list(flows.items()):
        if f.ended:
            if now - f.end_wall > 60:
                del flows[k]
            continue
        if now - f.last_wall > IDLE_S:
            out.write(summary(f, k, 'idle', 'idle', f.last_wall))
            del flows[k]
            continue
        if (not f.stalled and f.ls is not None and f.ls > f.lc and now - f.lc >= STALL_S):
            f.stalled = True
            f.stall_t = now
            out.write({'ev': 'stall', 'k': k, 't': round(now, 2), 'quiet': round(now - f.lc, 1),
                       'rs': f.rtx['s'], 'last': list(f.dq)[-12:], 'tl': tl_tail(f, 8)})


def handle(rec):
    p = parse(rec)
    if p is None:
        return
    if MODE == 'flags':
        on_flags(p)
    else:
        on_watch(p)


def main():
    fd = sys.stdin.fileno()
    buf = b''
    cur = None
    last_sweep = time.time()
    while True:
        r, _, _ = select.select([fd], [], [], 1.0)
        if r:
            data = os.read(fd, 65536)
            if not data:
                break
            buf += data
            parts = buf.split(b'\n')
            buf = parts.pop()
            for raw in parts:
                ln = raw.decode('utf-8', 'replace').rstrip('\r')
                if ln[:1].isdigit():
                    if cur:
                        handle(cur)
                    cur = ln
                elif cur is not None and ln.strip():
                    cur += ' ' + ln.strip()
        elif cur:
            handle(cur)
            cur = None
        now = time.time()
        if now - last_sweep >= 1:
            sweep(now)
            last_sweep = now
    if cur:
        handle(cur)


if __name__ == '__main__':
    main()
PYEOF
}

write_sampler() {
    cat > "$LIB/sampler.py" <<'PYEOF'
#!/usr/bin/env python3
# ssh-rec sampler: every 2 s the TCP state of all connections on the SSH port (ss -tin), every 10 s kernel counters.
import collections, json, os, re, subprocess, sys, time

PORT = int(os.environ.get('SSHREC_PORT', '22'))
WATCH = set(x for x in os.environ.get('SSHREC_WATCH', '').split(',') if x)
OUT = '/var/lib/ssh-rec/samples.jsonl'
MAXB = 60 * 1024 * 1024
RE_KV = re.compile(r'(\w+):(\S+)')
KEEP = ('rto', 'rtt', 'unacked', 'retrans', 'bytes_acked', 'bytes_received', 'lastsnd', 'lastrcv', 'lastack', 'cwnd')
TCP_KEYS = ('ActiveOpens', 'PassiveOpens', 'AttemptFails', 'EstabResets', 'CurrEstab', 'RetransSegs', 'OutRsts', 'InErrs')
EXT_KEYS = ('TCPTimeouts', 'TCPAbortOnTimeout', 'TCPAbortOnData', 'TCPAbortOnClose', 'TCPAbortOnMemory', 'TCPKeepAlive',
            'TCPSynRetrans', 'ListenOverflows', 'ListenDrops', 'TCPLostRetransmit', 'TCPSpuriousRTOs', 'TCPLossProbes',
            'TCPRcvQDrop', 'TCPBacklogDrop')


def parse_ss(text):
    conns, cur = {}, None
    for ln in text.splitlines():
        if not ln.strip():
            continue
        if ln[0] not in ' \t':
            f = ln.split()
            if len(f) < 5:
                cur = None
                continue
            try:
                st, rq, sq, peer = f[0], int(f[1]), int(f[2]), f[4]
            except ValueError:
                cur = None
                continue
            ip, _, pt = peer.rpartition(':')
            ip = ip.strip('[]').replace('::ffff:', '')
            cur = {'st': st, 'rq': rq, 'sq': sq, 'ip': ip, 'p': pt}
            conns[peer] = cur
        elif cur is not None:
            for k, v in RE_KV.findall(ln):
                if k in KEEP:
                    cur[k] = v
    return conns


def num(c, k, default=0):
    try:
        return int(float(c.get(k, default)))
    except (ValueError, TypeError):
        return default


def retrans_now(c):
    try:
        return int(c.get('retrans', '0/0').split('/')[0])
    except ValueError:
        return 0


def pick(c):
    o = {'sq': c['sq'], 'rq': c['rq']}
    for k in KEEP:
        if k in c:
            o[k] = c[k]
    return o


def kv_file(path, prefix):
    try:
        lines = open(path).read().splitlines()
    except IOError:
        return {}
    for i in range(0, len(lines) - 1, 2):
        if lines[i].startswith(prefix + ':') and lines[i + 1].startswith(prefix + ':'):
            names = lines[i].split()[1:]
            vals = lines[i + 1].split()[1:]
            try:
                return dict(zip(names, [int(v) for v in vals]))
            except ValueError:
                return {}
    return {}


def counters():
    tcp, ext = kv_file('/proc/net/snmp', 'Tcp'), kv_file('/proc/net/netstat', 'TcpExt')
    c = {k: tcp[k] for k in TCP_KEYS if k in tcp}
    c.update({k: ext[k] for k in EXT_KEYS if k in ext})
    o = {'c': c}
    try:
        o['la'] = float(open('/proc/loadavg').read().split()[0])
    except (IOError, ValueError):
        pass
    try:
        o['ct'] = int(open('/proc/sys/net/netfilter/nf_conntrack_count').read())
    except (IOError, ValueError):
        pass
    return o


class Out:
    def __init__(self, path):
        self.path, self.n = path, 0
        self.f = open(path, 'a')

    def write(self, o):
        self.f.write(json.dumps(o, separators=(',', ':')) + '\n')
        self.f.flush()
        self.n += 1
        if self.n % 100 == 0 and os.fstat(self.f.fileno()).st_size > MAXB:
            self.f.close()
            os.replace(self.path, self.path + '.1')
            self.f = open(self.path, 'a')


def main():
    out = Out(OUT)
    prev, first, last_c = {}, True, 0
    while True:
        t0 = time.time()
        try:
            txt = subprocess.run(['ss', '-Htin', '( sport = :%d )' % PORT],
                                 capture_output=True, text=True, timeout=15).stdout
            cur = parse_ss(txt)
        except Exception:
            time.sleep(2)
            continue
        t = time.time()
        est = {pr: c for pr, c in cur.items() if c['st'] == 'ESTAB'}
        gone = 0
        for pr, rec in prev.items():
            now = cur.get(pr)
            if now is None or now['st'] != 'ESTAB':
                gone += 1
                out.write({'ev': 'gone', 't': round(t, 1), 'ip': rec['last']['ip'], 'p': rec['last']['p'],
                           'life': round(t - rec['t0'], 1), 'ks': rec['ks'], 'to': now['st'] if now else 'none',
                           'last': pick(rec['last'])})
        newprev, new = {}, 0
        for pr, c in est.items():
            if pr in prev:
                newprev[pr] = {'t0': prev[pr]['t0'], 'ks': prev[pr]['ks'], 'last': c}
            else:
                new += 1
                newprev[pr] = {'t0': t, 'ks': 0 if first else 1, 'last': c}
        prev, first = newprev, False
        stalled = sum(1 for c in est.values() if (num(c, 'unacked') > 0 or c['sq'] > 0) and num(c, 'lastack') > 10000)
        rtx = sum(1 for c in est.values() if retrans_now(c) > 0)
        s = {'t': round(t, 1), 'est': len(est), 'new': new, 'gone': gone, 'stalled': stalled, 'rtx': rtx,
             'st': dict(collections.Counter(c['st'] for c in cur.values()))}
        w = [dict(pick(c), ip=c['ip'], p=c['p']) for c in est.values() if c['ip'] in WATCH]
        if w:
            s['w'] = w
        out.write(s)
        if t - last_c >= 10:
            last_c = t
            co = counters()
            co['t'] = round(t, 1)
            out.write(co)
        time.sleep(max(0.2, 2.0 - (time.time() - t0)))


if __name__ == '__main__':
    main()
PYEOF
}

write_runcap() {
    cat > "$LIB/run-cap.sh" <<'EOF'
#!/bin/bash
# usage: run-cap.sh flags|watch   (reads /etc/ssh-rec/env)
. /etc/ssh-rec/env
mode=$1
TD=$(command -v tcpdump) || exit 1
if [ "$mode" = flags ]; then
    F="(tcp port $SSHREC_PORT and tcp[tcpflags] & (tcp-syn|tcp-fin|tcp-rst) != 0) or (ip6 and ip6[6] = 6 and ip6[53] & 7 != 0 and (ip6[40:2] = $SSHREC_PORT or ip6[42:2] = $SSHREC_PORT))"
    "$TD" -d "$F" >/dev/null 2>&1 || F="tcp port $SSHREC_PORT and tcp[tcpflags] & (tcp-syn|tcp-fin|tcp-rst) != 0"
    OUTF=/var/lib/ssh-rec/flows.jsonl; MAXB=$((40*1024*1024))
else
    H=""
    for ip in $(echo "$SSHREC_WATCH" | tr ',' ' '); do
        [ -n "$H" ] && H="$H or "
        H="${H}host $ip"
    done
    [ -n "$H" ] || exit 0
    F="tcp port $SSHREC_PORT and ($H)"
    OUTF=/var/lib/ssh-rec/watch.jsonl; MAXB=$((60*1024*1024))
fi
exec bash -c 'set -o pipefail; "$1" -l -i any -nn -tt -v -s 128 "$0" 2>>"$2" | python3 "$3" "$4" "$5" "$6" "$7"' \
    "$F" "$TD" "/var/lib/ssh-rec/tcpdump-$mode.err" "$LIB/cap.py" "$mode" "$SSHREC_PORT" "$OUTF" "$MAXB"
EOF
    sed -i "s#\$LIB/cap.py#$LIB/cap.py#" "$LIB/run-cap.sh"
    chmod +x "$LIB/run-cap.sh"
}

write_units() {
    cat > /etc/systemd/system/ssh-rec.service <<EOF
[Unit]
Description=ssh-rec TCP state sampler
After=network.target
[Service]
EnvironmentFile=$ETC/env
ExecStart=/usr/bin/python3 $LIB/sampler.py
Restart=always
RestartSec=3
Nice=10
[Install]
WantedBy=multi-user.target
EOF
    for m in flags watch; do
        cat > /etc/systemd/system/ssh-rec-$m.service <<EOF
[Unit]
Description=ssh-rec tcpdump $m
After=network.target
[Service]
ExecStart=$LIB/run-cap.sh $m
Restart=always
RestartSec=3
Nice=10
[Install]
WantedBy=multi-user.target
EOF
    done
    systemctl daemon-reload
}

write_env() {   # $1 port, $2 watch list
    mkdir -p "$ETC"
    printf 'SSHREC_PORT=%s\nSSHREC_WATCH=%s\n' "$1" "$2" > "$ETC/env"
}

env_get() { grep "^$1=" "$ETC/env" 2>/dev/null | head -1 | cut -d= -f2-; }

detect_port() {
    local best=22 bestn=-1 p n
    for p in $(sshd -T 2>/dev/null | awk '$1=="port"{print $2}'); do
        n=$(ss -Htn state established "( sport = :$p )" 2>/dev/null | wc -l)
        if [ "$n" -gt "$bestn" ]; then best=$p; bestn=$n; fi
    done
    echo "$best"
}

valid_watch() {
    echo "$1" | tr ',' '\n' | while read -r ip; do
        [ -z "$ip" ] && continue
        echo "$ip" | grep -Eq '^[0-9a-fA-F:.]+$' || { echo bad; return; }
    done
}

apply_watch() {   # $1 list or off
    local w=$1
    [ "$w" = off ] && w=""
    [ -n "$w" ] && [ "$(valid_watch "$w")" = bad ] && die "bad IP list: $w"
    local port; port=$(env_get SSHREC_PORT)
    [ -n "$port" ] || die "not installed yet: run the install command first"
    write_env "$port" "$w"
    systemctl restart ssh-rec
    if [ -n "$w" ]; then systemctl enable --now ssh-rec-watch >/dev/null 2>&1; systemctl restart ssh-rec-watch
    else systemctl disable --now ssh-rec-watch >/dev/null 2>&1; fi
    say "watching: ${w:-nobody}"
}

install_all() {
    [ "$(id -u)" = 0 ] || die "run as root"
    command -v systemctl >/dev/null || die "systemd is required"
    command -v python3 >/dev/null || die "python3 is required"
    local port="" watch="" verbose=1
    while [ $# -gt 0 ]; do
        case "$1" in
            --watch) watch=${2:-}; shift ;;
            --no-verbose) verbose=0 ;;
            [0-9]*) port=$1 ;;
            *) die "unknown argument: $1" ;;
        esac
        shift
    done
    [ -n "$port" ] || port=$(detect_port)
    [ -n "$watch" ] && [ "$(valid_watch "$watch")" = bad ] && die "bad IP list: $watch"
    local free; free=$(df -Pm /var/lib | awk 'NR==2{print $4}')
    [ "${free:-0}" -gt 1500 ] || say "WARNING: less than 1.5 GB free on /var/lib (logs are capped at ~300 MB)"
    if ! command -v tcpdump >/dev/null; then
        say "installing tcpdump ..."
        apt-get update -qq >/dev/null 2>&1; DEBIAN_FRONTEND=noninteractive apt-get install -y -qq tcpdump >/dev/null 2>&1
    fi
    command -v tcpdump >/dev/null || say "WARNING: tcpdump could not be installed: the per-connection end reasons (flags capture) will be missing, the rest still works"
    mkdir -p "$LIB" "$DATA"
    write_cap; write_sampler; write_runcap
    write_env "$port" "$watch"
    write_units
    systemctl enable --now ssh-rec >/dev/null 2>&1
    systemctl restart ssh-rec
    if command -v tcpdump >/dev/null; then systemctl enable --now ssh-rec-flags >/dev/null 2>&1; systemctl restart ssh-rec-flags; fi
    if [ -n "$watch" ] && command -v tcpdump >/dev/null; then systemctl enable --now ssh-rec-watch >/dev/null 2>&1; systemctl restart ssh-rec-watch; fi
    if [ "$verbose" = 1 ]; then
        if grep -Eq '^\s*Include\s+/etc/ssh/sshd_config.d/' /etc/ssh/sshd_config 2>/dev/null && [ -d /etc/ssh/sshd_config.d ]; then
            rm -f /etc/ssh/sshd_config.d/00-ssh-rec.conf
            printf 'LogLevel VERBOSE\n' > "$SSHD_DROP"
            if sshd -t 2>/dev/null; then
                systemctl reload ssh >/dev/null 2>&1 || systemctl reload sshd >/dev/null 2>&1
            else
                rm -f "$SSHD_DROP"; say "WARNING: sshd config test failed, LogLevel left unchanged"
            fi
        else
            say "NOTE: sshd_config has no Include of sshd_config.d, LogLevel left unchanged"
        fi
        say "sshd LogLevel now: $(sshd -T 2>/dev/null | awk '$1=="loglevel"{print $2}')"
    fi
    sleep 4
    say "port=$port watch=${watch:-none}"
    for s in ssh-rec ssh-rec-flags ssh-rec-watch; do say "  $s: $(systemctl is-active $s 2>/dev/null)"; done
    if command -v tcpdump >/dev/null && [ "$(systemctl is-active ssh-rec-flags)" != active ]; then
        say "flags capture is not running; last error:"; tail -3 "$DATA/tcpdump-flags.err" 2>/dev/null
    fi
    say "recording started. In a few hours: bash <(curl -Ls <url of this script>) --report"
    say "to follow your own phone in detail: --watch YOUR.PHONE.IP   (not known? run --find)"
}

do_status() {
    say "port=$(env_get SSHREC_PORT) watch=$(env_get SSHREC_WATCH)"
    for s in ssh-rec ssh-rec-flags ssh-rec-watch; do say "  $s: $(systemctl is-active $s 2>/dev/null)"; done
    ls -l "$DATA" 2>/dev/null | awk 'NR>1{printf "  %-22s %8.1f MB\n",$9,$5/1048576}'
    say "sshd LogLevel: $(sshd -T 2>/dev/null | awk '$1=="loglevel"{print $2}')"
}

do_find() {
    local port; port=$(env_get SSHREC_PORT); [ -n "$port" ] || port=$(detect_port)
    snap() { ss -Htn state established "( sport = :$port )" | awk '{print $4}' | sed -E 's/^\[?(::ffff:)?//; s/\]?:[0-9]+$//' | sort -u; }
    local a b
    a=$(snap)
    say "now connect from your phone (40 s) ..."
    sleep 40
    b=$(snap)
    say "client IPs that appeared during these 40 s (one of them is yours):"
    comm -13 <(echo "$a") <(echo "$b")
}

do_stop() {
    systemctl disable --now ssh-rec ssh-rec-flags ssh-rec-watch >/dev/null 2>&1
    say "stopped (data kept in $DATA)"
}

do_remove() {
    systemctl disable --now ssh-rec ssh-rec-flags ssh-rec-watch >/dev/null 2>&1
    rm -f /etc/systemd/system/ssh-rec.service /etc/systemd/system/ssh-rec-flags.service /etc/systemd/system/ssh-rec-watch.service
    systemctl daemon-reload
    rm -rf "$LIB" "$DATA" "$ETC"
    if [ -f "$SSHD_DROP" ] || [ -f /etc/ssh/sshd_config.d/00-ssh-rec.conf ]; then
        rm -f "$SSHD_DROP" /etc/ssh/sshd_config.d/00-ssh-rec.conf
        sshd -t 2>/dev/null && { systemctl reload ssh >/dev/null 2>&1 || systemctl reload sshd >/dev/null 2>&1; }
    fi
    say "removed everything (sshd LogLevel back to: $(sshd -T 2>/dev/null | awk '$1=="loglevel"{print $2}'))"
}

do_report() {
    [ -d "$DATA" ] || die "nothing recorded yet"
    python3 - "${1:-0}" <<'PYEOF'
import collections, json, os, re, subprocess, sys, time

D = '/var/lib/ssh-rec'
hours = float(sys.argv[1]) if len(sys.argv) > 1 else 0.0
now = time.time()
t_min = now - hours * 3600 if hours > 0 else 0
TZ = 12600  # Tehran UTC+3:30


def hm(t):
    return time.strftime('%H:%M:%S', time.gmtime(t + TZ))


def hmd(t):
    return time.strftime('%m-%d %H:%M', time.gmtime(t + TZ))


def load(name):
    out = []
    for p in (D + '/' + name + '.1', D + '/' + name):
        try:
            with open(p) as f:
                for ln in f:
                    try:
                        o = json.loads(ln)
                    except ValueError:
                        continue
                    if o.get('t', 0) >= t_min:
                        out.append(o)
        except IOError:
            pass
    return out


def med(a):
    s = sorted(a)
    return s[len(s) // 2] if s else None


def fd(s):
    s = float(s)
    if s < 120:
        return '%.0fs' % s
    if s < 7200:
        return '%.1fm' % (s / 60)
    return '%.1fh' % (s / 3600)


def pct(a, b):
    return 100.0 * a / b if b else 0.0


env = {}
try:
    for ln in open('/etc/ssh-rec/env'):
        k, _, v = ln.strip().partition('=')
        env[k] = v
except IOError:
    pass
watch = [x for x in env.get('SSHREC_WATCH', '').split(',') if x]
act = []
for s in ('ssh-rec', 'ssh-rec-flags', 'ssh-rec-watch'):
    try:
        r = subprocess.run(['systemctl', 'is-active', s], capture_output=True, text=True)
        act.append('%s=%s' % (s[8:] or 'sampler', r.stdout.strip()))
    except OSError:
        act.append('%s=?' % s)
print('== ssh-rec report ==  port=%s watch=%s  %s  (all times Tehran)' % (env.get('SSHREC_PORT'), ','.join(watch) or '-', ' '.join(act)))

# ---------------------------------------------------------------- 1. all users
fl = [o for o in load('flows.jsonl') if o.get('ev') == 'end']
print('\n[1] ALL USERS: who ended each connection first (tcpdump FIN/RST)')
if not fl:
    print('  no data')
else:
    print('  %s .. %s, %d connections ended' % (hmd(min(o['t'] for o in fl)), hmd(max(o['t'] for o in fl)), len(fl)))
    names = {'cli_fin': 'client FIN (client closed)', 'cli_rst': 'client RST', 'srv_fin': 'server FIN (sshd closed)',
             'srv_rst': 'server RST'}
    how = collections.Counter(o['how'] for o in fl)
    for h, c in how.most_common():
        lv = [o['life'] for o in fl if o['how'] == h and o.get('life') is not None]
        print('  %-26s %6d %4.0f%%  median life %s' % (names.get(h, h), c, pct(c, len(fl)), fd(med(lv)) if lv else '?'))
    lives = [o['life'] for o in fl if o.get('life') is not None]
    if lives:
        edges = [(0, 30, '<30s'), (30, 60, '30-60s'), (60, 120, '1-2m'), (120, 180, '2-3m'), (180, 300, '3-5m'),
                 (300, 600, '5-10m'), (600, 1800, '10-30m'), (1800, 3600, '30-60m'), (3600, 1e12, '>1h')]
        print('  lifetime of connections whose start was seen (%d):' % len(lives))
        print('   ' + '  '.join('%s:%d(%.0f%%)' % (n, sum(1 for x in lives if lo <= x < hi), pct(sum(1 for x in lives if lo <= x < hi), len(lives))) for lo, hi, n in edges))
        bins = collections.Counter(int(x // 5) * 5 for x in lives).most_common(4)
        print('  most common lifetimes (5 s bins): ' + ', '.join('%d-%ds:%d(%.0f%%)' % (b, b + 5, c, pct(c, len(lives))) for b, c in bins))
    cr = [o for o in fl if o['how'] == 'cli_rst' and o.get('ttl_syn') and o.get('ttl_end')]
    if cr:
        mism = [o for o in cr if abs(o['ttl_syn'] - o['ttl_end']) >= 3]
        print('  client RSTs with TTL different from the same connection\'s SYN (forged-RST hint): %d of %d' % (len(mism), len(cr)))
        for o in mism[:4]:
            print('    %s syn_ttl=%s rst_ttl=%s life=%s' % (o['k'], o['ttl_syn'], o['ttl_end'], fd(o['life']) if o.get('life') else '?'))
    ts = collections.Counter(o['ttl_syn'] for o in fl if o.get('ttl_syn'))
    if ts:
        print('  client SYN TTL values: ' + ', '.join('%s:%d' % kv for kv in ts.most_common(5)))
    per_min = collections.Counter(int(o['t'] // 60) for o in fl)
    if per_min:
        md = med(list(per_min.values()))
        top = per_min.most_common(5)
        print('  endings per minute: median %s; busiest: %s' % (md, ', '.join('%s=%d' % (hm(m * 60)[:5], c) for m, c in top)))

# ---------------------------------------------------------------- 2. watched IPs
wv = load('watch.jsonl')
print('\n[2] WATCHED IPs: detail of each connection end and stall')
if not watch:
    print('  no watched IP (use --watch YOUR.IP to follow your own phone)')
elif not wv:
    print('  no data yet for %s' % ','.join(watch))
else:
    ends = [o for o in wv if o['ev'] in ('end', 'idle')]
    print('  %d ended connections, %d stalls, %d resumes' % (len(ends), sum(1 for o in wv if o['ev'] == 'stall'), sum(1 for o in wv if o['ev'] == 'resume')))
    for o in wv[-14:]:
        if o['ev'] == 'stall':
            print('  STALL  %s %s server sends, client silent %ss, server retransmits=%s' % (hm(o['t']), o['k'], o['quiet'], o.get('rs')))
            print('         last (sec:c|s:flags:payload): ' + ' '.join('+%.1f:%s:%s:%d' % (x[0], x[1], x[2], x[4]) for x in o['last'][-8:]))
        elif o['ev'] == 'resume':
            print('  RESUME %s %s after %ss' % (hm(o['t']), o['k'], o['gap']))
        else:
            tl = o.get('tl', [])
            print('  END    %s %s dur=%s how=%s  c>s %dB/%dp  s>c %dB/%dp  retrans c=%d s=%d  zero-win=%d  ttl syn/last/end=%s'
                  % (hm(o['t']), o['k'], fd(o['dur']), o['how'], o['bc'], o['pc'], o['bs'], o['ps'], o['rc'], o['rs'], o['zw'], o['ttl']))
            print('         server->client KB per 5 s (last): ' + ' '.join('%d' % (x[2] // 1024) for x in tl[-10:]))
            print('         last packets (sec:c|s:flags:payload): ' + ' '.join('+%.1f:%s:%s:%d' % (x[0], x[1], x[2], x[4]) for x in o['last'][-8:]))

# ---------------------------------------------------------------- 3. sampler
sm = load('samples.jsonl')
smp = [o for o in sm if 'est' in o]
gone = [o for o in sm if o.get('ev') == 'gone']
cs = [o for o in sm if 'c' in o]
print('\n[3] SERVER VIEW (ss every 2 s, kernel counters every 10 s)')
if not smp:
    print('  no data')
else:
    e = [o['est'] for o in smp]
    print('  %s .. %s  established: min %d avg %d max %d' % (hmd(smp[0]['t']), hmd(smp[-1]['t']), min(e), sum(e) // len(e), max(e)))
    stl = [o for o in smp if o['stalled'] >= max(3, o['est'] * 0.05)]
    mx = sorted(smp, key=lambda o: -o['stalled'])[:3]
    print('  stuck connections (unacked data, no ack for >10 s): max %d at %s; samples with >=5%% stuck: %d of %d'
          % (mx[0]['stalled'], ', '.join(hm(o['t']) + '=' + str(o['stalled']) for o in mx), len(stl), len(smp)))
    sts = collections.Counter()
    for o in smp:
        for k, v in o.get('st', {}).items():
            sts[k] = max(sts[k], v)
    print('  max simultaneous per TCP state: ' + ', '.join('%s=%d' % kv for kv in sts.most_common(6)))
    if gone:
        known = [g for g in gone if g.get('ks')]
        print('  connections that left ESTABLISHED: %d (start seen: %d)' % (len(gone), len(known)))
        to = collections.Counter(g['to'] for g in gone)
        print('   became: ' + ', '.join('%s=%d' % kv for kv in to.most_common(6)) + '   (none = reset/vanished, CLOSE-WAIT = client closed first, FIN-WAIT = server closed first)')
        bh = [g for g in gone if int(float(g['last'].get('unacked', 0))) > 0 and int(float(g['last'].get('lastack', 0))) > 10000]
        print('   last state had unacked data and no ack for >10 s (silent-path-loss hint): %d (%.0f%%)' % (len(bh), pct(len(bh), len(gone))))
        if known:
            print('   median life of those with known start: %s' % fd(med([g['life'] for g in known])))
        bymin = collections.Counter(int(g['t'] // 60) for g in gone)
        print('   leaving per minute: median %s; busiest: %s' % (med(list(bymin.values())), ', '.join('%s=%d' % (hm(m * 60)[:5], c) for m, c in bymin.most_common(4))))
    if len(cs) >= 2:
        a, b = cs[0], cs[-1]
        d = {k: b['c'][k] - a['c'].get(k, 0) for k in b['c'] if k not in ('CurrEstab',)}
        print('  kernel counters over %s: ' % fd(b['t'] - a['t']) + ', '.join('%s=%d' % (k, v) for k, v in sorted(d.items(), key=lambda kv: -kv[1]) if v)[:600])
        for key in ('RetransSegs', 'OutRsts', 'EstabResets', 'TCPTimeouts', 'TCPAbortOnTimeout'):
            ds = [(cs[i]['t'], cs[i]['c'].get(key, 0) - cs[i - 1]['c'].get(key, 0)) for i in range(1, len(cs)) if key in cs[i]['c']]
            ds = [x for x in ds if x[1] > 0]
            if ds:
                top = sorted(ds, key=lambda x: -x[1])[:3]
                print('   %s per 10 s peaks: %s' % (key, ', '.join('%s=%d' % (hm(t), v) for t, v in top)))
        print('  load max %.2f, conntrack max %s' % (max(o.get('la', 0) for o in cs), max(o.get('ct', 0) for o in cs)))

# ---------------------------------------------------------------- 4. sshd log
print('\n[4] SSHD LOG (journal, last %d min)' % (min(int(hours * 60), 360) if hours > 0 else 120))
mins = min(int(hours * 60), 360) if hours > 0 else 120
pats = collections.OrderedDict([
    ('Accepted', r'Accepted '), ('Failed password', r'Failed password'), ('Disconnected from', r'Disconnected from'),
    ('Received disconnect', r'Received disconnect'), ('Connection closed by', r'Connection closed by'),
    ('Connection reset by', r'Connection reset by'), ('Timeout, client not responding', r'Timeout, client not responding'),
    ('kex_exchange_identification', r'kex_exchange_identification'), ('NOUSER', r'NOUSER'), ('MaxStartups', r'(?i)maxstartups')])
cnt = collections.Counter()
hosts, ports, why = collections.Counter(), collections.Counter(), collections.Counter()
last = collections.deque(maxlen=14)
re_ct = re.compile(r'connect_to (\S+) port (\d+): (.*?)\.?$')
total = 0
try:
    p = subprocess.Popen(['journalctl', '-t', 'sshd', '--since', '-%dmin' % mins, '--no-pager', '-o', 'cat'],
                         stdout=subprocess.PIPE, text=True, errors='replace')
    src = p.stdout
except OSError:
    src = []
for ln in src:
    total += 1
    for name, rx in pats.items():
        if re.search(rx, ln):
            cnt[name] += 1
    m = re_ct.search(ln)
    if m:
        cnt['error: connect_to'] += 1
        hosts[m.group(1)] += 1
        ports[m.group(2)] += 1
        why[m.group(3)[:40]] += 1
    elif watch and any(w in ln for w in watch):
        last.append(ln.strip()[:170])
print('  lines %d: ' % total + ', '.join('%s=%d' % (k, v) for k, v in cnt.items()))
if cnt['error: connect_to']:
    n = cnt['error: connect_to']
    print('  "error: connect_to": %d (%.1f/s). top ports: %s' % (n, n / (mins * 60.0), ', '.join('%s:%d' % kv for kv in ports.most_common(6))))
    print('   top destinations: ' + ', '.join('%s:%d' % kv for kv in hosts.most_common(8)))
    print('   reasons: ' + ', '.join('%s:%d' % kv for kv in why.most_common(4)))
if last:
    print('  sshd lines mentioning watched IPs:')
    for ln in last:
        print('   ' + ln)
if total == 0:
    print('  (journal has no sshd lines)')
PYEOF
}

case "${1:-}" in
    --report) shift; do_report "${1:-0}" ;;
    --status) do_status ;;
    --stop) do_stop ;;
    --remove) do_remove ;;
    --find) do_find ;;
    --watch) [ "$#" -ge 2 ] || die "usage: --watch IP[,IP] | off"; apply_watch "$2" ;;
    -h|--help) sed -n '2,25p' "$0" ;;
    *) install_all "$@" ;;
esac
