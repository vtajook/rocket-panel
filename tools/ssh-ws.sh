#!/bin/bash
# ssh-ws: SSH over WebSocket (+TLS on 443) on a clean Ubuntu/Debian server. Separate test project, not part of
# the Rocket panel installer.
#
#   bash ssh-ws.sh your.domain.com     install (the domain's A record must already point to this server)
#   bash ssh-ws.sh --adduser [name]    add one more SSH user with a random password (prints ready-to-copy values)
#   bash ssh-ws.sh --harden            secret path (probes get a plain 404 page) + TLS 1.3 only; prints the new payload
#   bash ssh-ws.sh --loosen            back to the open /ws path and TLS 1.2+1.3
#   bash ssh-ws.sh --record            start a background recorder of the TCP health of every client connection on 443
#   bash ssh-ws.sh --record-show [N]   print the last N recorder lines (default 80)   --record-stop  stop it
#   bash ssh-ws.sh --shape on [N]|off  randomize size/timing of the first N (default 4) packets the server sends back; the rest is untouched (experimental)
#   bash ssh-ws.sh --check             status + a real end-to-end test
#   bash ssh-ws.sh --remove            undo everything (nginx stays installed, its default site comes back)
#
# What it builds:  client --TLS 443 (or plain 80)--> nginx --> small bridge (127.0.0.1:10015) --> sshd (22)
# nginx serves a normal web page on every path; a request carrying "Upgrade: websocket" (any path) is handed to the
# bridge, which answers "101 Switching Protocols" and then carries the raw SSH stream, the way NetMod and
# HTTP Custom "SSH + WebSocket / payload" modes expect it.
set -u

STATE=/etc/ssh-ws
TLSPORT=${WS_TLS_PORT:-$(cat "$STATE/tlsport" 2>/dev/null || echo 443)}   # install with WS_TLS_PORT=2096 to use another TLS port
case "$TLSPORT" in ''|*[!0-9]*) echo "WS_TLS_PORT must be a number"; exit 1;; esac
BRIDGE=/usr/local/bin/ssh-ws-bridge
UNIT=/etc/systemd/system/ssh-ws-bridge.service
NGX=/etc/nginx/conf.d/ssh-ws.conf
SNIP=/etc/nginx/snippets/ssh-ws.conf
SSHD_DROP=/etc/ssh/sshd_config.d/99-ssh-ws-test.conf
TESTUSER=wstest
GROUP=wsusers
BPORT=10015
say() { printf '%s\n' "$*"; }

e2e_test() {   # $1 = domain, $2 = tls|plain
    python3 - "$1" "$2" "$(cat "$STATE/path" 2>/dev/null || echo /ws)" "$TLSPORT" <<'PYEOF'
import socket, ssl, sys
host, mode, path, tport = sys.argv[1], sys.argv[2], sys.argv[3], int(sys.argv[4])
try:
    raw = socket.create_connection((host, tport if mode == "tls" else 80), 8)
    if mode == "tls":
        ctx = ssl.create_default_context()
        raw = ctx.wrap_socket(raw, server_hostname=host)
    raw.settimeout(8)
    raw.sendall(("GET %s HTTP/1.1\r\nHost: %s\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n" % (path, host)).encode())
    buf = b""
    while b"\r\n\r\n" not in buf:
        d = raw.recv(4096)
        if not d:
            break
        buf += d
    head, _, rest = buf.partition(b"\r\n\r\n")
    ok101 = head.startswith(b"HTTP/1.1 101")
    while ok101 and b"\n" not in rest:
        d = raw.recv(4096)
        if not d:
            break
        rest += d
    print("101=%s ssh_banner=%s" % ("yes" if ok101 else "NO", "yes" if rest.startswith(b"SSH-") else "NO"))
except Exception as e:
    print("error: %s" % e)
PYEOF
}

enable_password_login() {   # password login only for members of the wsusers group, even if the server disables it globally
    getent group "$GROUP" >/dev/null || groupadd "$GROUP"
    printf 'Match Group %s\n    PasswordAuthentication yes\n' "$GROUP" > "$SSHD_DROP"
    if sshd -t 2>/dev/null; then
        systemctl reload ssh >/dev/null 2>&1 || systemctl reload sshd >/dev/null 2>&1
        return 0
    fi
    rm -f "$SSHD_DROP"
    return 1
}

print_values() {   # $1 user  $2 password
    local D P; D=$(cat "$STATE/domain"); P=$(cat "$STATE/path" 2>/dev/null || echo /ws)
    say ""
    say "---- values for NetMod / HTTP Custom (SSH + WebSocket) ----"
    say "server / host : $D"
    say "TLS port      : $TLSPORT   (SNI: $D)"
    say "plain port    : 80"
    say "SSH user      : $1"
    say "SSH password  : $2"
    say "path          : $P"
    say "payload       : GET $P HTTP/1.1[crlf]Host: $D[crlf]Upgrade: websocket[crlf][crlf]"
    say "-----------------------------------------------------------"
}

write_bridge() {
    cat > "$BRIDGE" <<'PYEOF'
#!/usr/bin/env python3
import asyncio, base64, hashlib, os, random

LISTEN = ("127.0.0.1", int(os.environ.get("WSB_PORT", "10015")))
TARGET = ("127.0.0.1", int(os.environ.get("WSB_TARGET", "22")))
SHAPE = os.environ.get("WSB_SHAPE", "0") == "1"
SHAPE_N = int(os.environ.get("WSB_SHAPE_N", "4"))   # only the first N server->phone reads are reshaped, the rest passes untouched (full speed)
GUID = b"258EAFA5-E914-47DA-95CA-C5AB0DC85B11"


async def pipe(r, w, shape=False):
    first = True
    done = 0
    try:
        while True:
            d = await r.read(65536)
            if not d:
                break
            if shape and done < SHAPE_N:
                # server -> phone only, and only for the first SHAPE_N reads (the SSH banner and key exchange):
                # random chunk sizes and now and then a tiny pause, so the start of the stream is not the fixed
                # fingerprint of an SSH session. Afterwards data is written as is, so speed is not affected.
                done += 1
                i = 0
                while i < len(d):
                    n = random.randint(40, 300) if first else (random.choice((random.randint(100, 700), random.randint(700, 1400), random.randint(1400, 5000))))
                    w.write(d[i:i + n])
                    await w.drain()
                    i += n
                    if first or random.random() < 0.12:
                        await asyncio.sleep(random.uniform(0.0005, 0.004))
                first = False
            else:
                w.write(d)
                await w.drain()
    except Exception:
        pass
    finally:
        try:
            w.close()
        except Exception:
            pass


async def handle(cr, cw):
    try:
        head = await asyncio.wait_for(cr.readuntil(b"\r\n\r\n"), 10)
    except Exception:
        cw.close()
        return
    key = b""
    for line in head.split(b"\r\n"):
        if line.lower().startswith(b"sec-websocket-key:"):
            key = line.split(b":", 1)[1].strip()
    resp = b"HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
    if key:
        resp += b"Sec-WebSocket-Accept: " + base64.b64encode(hashlib.sha1(key + GUID).digest()) + b"\r\n"
    resp += b"\r\n"
    try:
        ur, uw = await asyncio.open_connection(*TARGET)
    except Exception:
        cw.write(b"HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n")
        cw.close()
        return
    cw.write(resp)
    await cw.drain()
    await asyncio.gather(pipe(cr, uw), pipe(ur, cw, SHAPE))


async def main():
    srv = await asyncio.start_server(handle, *LISTEN)
    async with srv:
        await srv.serve_forever()


asyncio.run(main())
PYEOF
    chmod 755 "$BRIDGE"
}

remove_all() {
    systemctl disable --now ssh-ws-bridge.service >/dev/null 2>&1
    rm -f "$UNIT" "$BRIDGE" "$NGX" "$SNIP"
    if [ -f "$STATE/default-site-moved" ] && [ ! -e /etc/nginx/sites-enabled/default ]; then
        ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default 2>/dev/null
    fi
    if command -v nginx >/dev/null && nginx -t >/dev/null 2>&1; then systemctl reload nginx >/dev/null 2>&1; fi
    for u in $(getent group "$GROUP" 2>/dev/null | cut -d: -f4 | tr ',' ' ') "$TESTUSER"; do
        if id "$u" >/dev/null 2>&1; then
            pkill -u "$u" >/dev/null 2>&1
            userdel -r "$u" >/dev/null 2>&1
        fi
    done
    getent group "$GROUP" >/dev/null && groupdel "$GROUP" >/dev/null 2>&1
    if [ -f "$SSHD_DROP" ]; then
        rm -f "$SSHD_DROP"
        systemctl reload ssh >/dev/null 2>&1 || systemctl reload sshd >/dev/null 2>&1
    fi
    if [ -f "$STATE/domain" ] && command -v certbot >/dev/null; then
        certbot delete --cert-name "$(cat "$STATE/domain")" --non-interactive >/dev/null 2>&1
    fi
    rm -f /etc/letsencrypt/renewal-hooks/deploy/ssh-ws-reload.sh
    rm -rf "$STATE"
    systemctl daemon-reload >/dev/null 2>&1
}

case "${1:-}" in
--remove)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    remove_all
    say "removed: nginx config, bridge, test user and certificate are gone. (nginx itself stays installed.)"
    exit 0 ;;
--adduser)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    [ -f "$STATE/domain" ] || { say "not installed yet: run the install first"; exit 1; }
    U="${2:-u$(tr -dc 'a-z' </dev/urandom | head -c 6)}"
    [[ "$U" =~ ^[a-z][a-z0-9_-]{2,30}$ ]] || { say "user name: letters first, then letters/digits (never only digits)"; exit 1; }
    id "$U" >/dev/null 2>&1 && { say "user $U already exists"; exit 1; }
    enable_password_login || { say "could not enable password login (sshd -t failed). Nothing was added."; exit 1; }
    PW=$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 16)
    useradd -m -s /usr/sbin/nologin -G "$GROUP" "$U" && echo "$U:$PW" | chpasswd || { say "could not create the user"; exit 1; }
    id "$TESTUSER" >/dev/null 2>&1 && usermod -aG "$GROUP" "$TESTUSER" >/dev/null 2>&1
    print_values "$U" "$PW"
    say "remove only this user: userdel -r $U     remove everything: bash ssh-ws.sh --remove"
    exit 0 ;;
--harden)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    [ -f "$STATE/domain" ] || { say "not installed yet: run the install first"; exit 1; }
    [ -f "$STATE/snippet.orig" ] || cp "$SNIP" "$STATE/snippet.orig"
    [ -f "$STATE/nginx.orig" ] || cp "$NGX" "$STATE/nginx.orig"
    SECRET="/$(tr -dc 'a-z0-9' </dev/urandom | head -c 12)"
    cat > "$SNIP" <<EOF
# only this secret path, and only with a websocket upgrade, reaches the bridge; everything else is a normal website
location = $SECRET {
    if (\$http_upgrade !~* websocket) { return 404; }
    proxy_pass http://127.0.0.1:$BPORT;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host \$host;
    proxy_read_timeout 1d;
    proxy_send_timeout 1d;
    proxy_buffering off;
    proxy_request_buffering off;
}
location / {
    root /var/www/html;
    index index.html;
}
EOF
    sed -i 's/ssl_protocols TLSv1.2 TLSv1.3;/ssl_protocols TLSv1.3;/' "$NGX"
    if ! nginx -t >/dev/null 2>&1; then
        say "nginx config test failed. Going back."; cp "$STATE/snippet.orig" "$SNIP"; cp "$STATE/nginx.orig" "$NGX"; nginx -t 2>&1 | tail -3; exit 1
    fi
    echo "$SECRET" > "$STATE/path"
    systemctl reload nginx
    sleep 1
    say "end-to-end TLS $TLSPORT: $(e2e_test "$(cat "$STATE/domain")" tls)"
    print_values "<same user>" "<same password>"
    say "Only the payload changed (path). Re-export the link from NetMod once and use it as the new template."
    say "Port 80 carries the same secret path without TLS (the SSH banner is visible there): give customers the TLS port only."
    say "back to the open version: bash ssh-ws.sh --loosen"
    exit 0 ;;
--loosen)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    [ -f "$STATE/snippet.orig" ] || { say "nothing to undo"; exit 0; }
    cp "$STATE/snippet.orig" "$SNIP"; cp "$STATE/nginx.orig" "$NGX"
    rm -f "$STATE/path" "$STATE/snippet.orig" "$STATE/nginx.orig"
    nginx -t >/dev/null 2>&1 && systemctl reload nginx
    say "back to the open /ws path and TLS 1.2+1.3"
    exit 0 ;;
--record)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    mkdir -p "$STATE"
    cat > "$STATE/record.sh" <<'RECEOF'
#!/bin/bash
# every 5 s: one line per client connection on 443 (time, client, queue, rto, rtt, unacked, retrans, backoff ...)
LOG=/var/log/ws-ss.log
while :; do
    T=$(date +%T)
    ss -Htin '( sport = :443 )' 2>/dev/null | paste - - | grep ESTAB | awk -v t="$T" '{
        o = t " " $5 " sendq=" $3
        for (i = 6; i <= NF; i++)
            if ($i ~ /^(rto|rtt|unacked|retrans|backoff|lost|bytes_acked|bytes_received|delivery_rate):/) o = o " " $i
        print o }' >> "$LOG"
    # the server's own side: can it open connections to the internet right now? (syn = connections stuck opening,
    # out = established outgoing ones, tg = time to connect to Telegram's API, "fail" = no connection in 3 s)
    SYN=$(ss -Htn state syn-sent 2>/dev/null | wc -l)
    OUT=$(ss -Htn state established 2>/dev/null | awk '$3 !~ /:(22|443)$/ && $4 !~ /:(22|443)$/' | wc -l)
    TG=$(curl -4 -s -m 3 -o /dev/null -w '%{time_connect}' https://api.telegram.org 2>/dev/null || echo fail)
    # real download speed of this server to the internet right now (bytes/s, 1 MB test, 4 s limit)
    SPD=$(curl -4 -s -m 4 -o /dev/null -w '%{speed_download}' 'https://speed.cloudflare.com/__down?bytes=1000000' 2>/dev/null | cut -d. -f1)
    echo "$T SERVER syn=$SYN out=$OUT tg=$TG server_dl_Bps=${SPD:-fail}" >> "$LOG"
    [ "$(stat -c%s "$LOG" 2>/dev/null || echo 0)" -gt 20000000 ] && : > "$LOG"
    sleep 2
done
RECEOF
    sed -i "s/:443 )/:$TLSPORT )/; s/(22|443)/(22|$TLSPORT)/g" "$STATE/record.sh"
    chmod 755 "$STATE/record.sh"
    systemctl stop ws-ss-rec.service >/dev/null 2>&1
    systemd-run --quiet --unit=ws-ss-rec --description="ws-ss recorder" "$STATE/record.sh" && say "recording to /var/log/ws-ss.log every 5 s (survives your SSH logout, stops at reboot)."
    say "when a stall happens, note the time. read it later with:  bash ssh-ws.sh --record-show 80"
    exit 0 ;;
--record-show)
    N="${2:-80}"
    [ -s /var/log/ws-ss.log ] || { say "no recorded lines yet (is --record running?)"; exit 0; }
    tail -n "$N" /var/log/ws-ss.log
    exit 0 ;;
--record-stop)
    systemctl stop ws-ss-rec.service >/dev/null 2>&1
    say "recorder stopped (the log file /var/log/ws-ss.log stays)"
    exit 0 ;;
--shape)
    [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
    [ -f "$UNIT" ] || { say "not installed yet: run the install first"; exit 1; }
    case "${2:-}" in
    on|off) ;;
    *) say "usage: bash ssh-ws.sh --shape on [N]|off     (N = how many of the first server->phone packets to reshape, default 4)"; exit 1 ;;
    esac
    SN="${3:-4}"
    case "$SN" in ''|*[!0-9]*) say "N must be a number"; exit 1;; esac
    write_bridge
    sed -i '/^Environment=WSB_SHAPE/d' "$UNIT"
    if [ "$2" = on ]; then sed -i "/^Environment=WSB_TARGET=/a Environment=WSB_SHAPE=1\nEnvironment=WSB_SHAPE_N=$SN" "$UNIT"; fi
    systemctl daemon-reload
    systemctl restart ssh-ws-bridge.service
    sleep 1
    say "shaping: $2 $([ "$2" = on ] && echo "(first $SN packets only)")   (the phone's connection restarts once)"
    say "end-to-end TLS $TLSPORT: $(e2e_test "$(cat "$STATE/domain")" tls)"
    exit 0 ;;
--check)
    D=$(cat "$STATE/domain" 2>/dev/null)
    [ -n "$D" ] || { say "not installed"; exit 0; }
    systemctl is-active ssh-ws-bridge.service | sed 's/^/bridge: /'
    systemctl is-active nginx | sed 's/^/nginx:  /'
    say "domain: $D"
    say "end-to-end over TLS $TLSPORT:  $(e2e_test "$D" tls)"
    say "end-to-end over plain 80: $(e2e_test "$D" plain)"
    exit 0 ;;
esac

DOMAIN="${1:-}"
[ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
[[ "$DOMAIN" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$ ]] || { say "usage: bash ssh-ws.sh your.domain.com   (or --check / --remove)"; exit 1; }
command -v apt-get >/dev/null || { say "this script needs Ubuntu/Debian (apt). Nothing was changed."; exit 1; }

# 1) checks before anything is touched
SERVER_IP=$(curl -4 -s -m 8 https://api.ipify.org)
DNS_IP=$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk 'NR==1{print $1}')
# a server with several IPs (e.g. .207 and .208) is fine when the domain points to ANY address that is on this machine
if [ -n "$DNS_IP" ] && ip -4 -o addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | grep -qx "$DNS_IP"; then
    SERVER_IP="$DNS_IP"
fi
if [ -z "$SERVER_IP" ] || [ "$DNS_IP" != "$SERVER_IP" ]; then
    say "DNS does not match. $DOMAIN points to: ${DNS_IP:-nothing}, this server is: ${SERVER_IP:-unknown}."
    say "Make the A record of $DOMAIN point to $SERVER_IP (Cloudflare: grey cloud / DNS only), wait a minute, run again. Nothing was changed."
    exit 1
fi
if [ ! -d "$STATE" ]; then
    # an nginx that is already running (e.g. the default site left behind by an earlier --remove) is fine: the installer
    # takes over its port 80 and puts the default site back on --remove. Anything else on these ports stops the install.
    BUSY=$(ss -ltnpH "( sport = :80 or sport = :$TLSPORT )" 2>/dev/null | grep -vc 'users:(("nginx"')
    [ "$BUSY" = 0 ] || { say "port 80 or $TLSPORT is already in use on this server (not by nginx). Nothing was changed."; ss -ltnp "( sport = :80 or sport = :$TLSPORT )" | head -5; exit 1; }
fi
SSH_PORT=$(sshd -T 2>/dev/null | awk '/^port /{print $2; exit}')
SSH_PORT=${SSH_PORT:-22}

# 2) packages
say "installing nginx, certbot, python3 ..."
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq >/dev/null 2>&1
apt-get install -y -qq nginx certbot python3 >/dev/null 2>&1 || { say "package install failed. Nothing else was changed."; exit 1; }
command -v nginx >/dev/null && command -v certbot >/dev/null || { say "nginx/certbot are missing after install. Stopping."; exit 1; }

mkdir -p "$STATE" /var/www/html /etc/nginx/snippets
echo "$DOMAIN" > "$STATE/domain"
echo "$TLSPORT" > "$STATE/tlsport"

# 3) the bridge: HTTP upgrade -> 101 -> raw bytes to sshd
write_bridge

cat > "$UNIT" <<EOF
[Unit]
Description=SSH over WebSocket bridge
After=network.target

[Service]
Environment=WSB_PORT=$BPORT
Environment=WSB_TARGET=$SSH_PORT
ExecStart=$BRIDGE
Restart=always
RestartSec=1

[Install]
WantedBy=multi-user.target
EOF

# 4) nginx: first only port 80 (needed to get the certificate), then 443 as well
cat > "$SNIP" <<EOF
# any path: a websocket upgrade goes to the bridge
location /ws {
    proxy_pass http://127.0.0.1:$BPORT;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host \$host;
    proxy_read_timeout 1d;
    proxy_send_timeout 1d;
    proxy_buffering off;
    proxy_request_buffering off;
}
location / {
    if (\$http_upgrade ~* websocket) { rewrite ^ /ws last; }
    root /var/www/html;
    index index.html;
}
EOF
[ -f /var/www/html/index.html ] && grep -q "ssh-ws" /var/www/html/index.html 2>/dev/null || cat > /var/www/html/index.html <<'EOF'
<!doctype html><html><head><meta charset="utf-8"><title>Welcome</title></head><body><h1>Welcome</h1><p>It works.</p></body></html><!-- ssh-ws -->
EOF
if [ -e /etc/nginx/sites-enabled/default ]; then
    rm -f /etc/nginx/sites-enabled/default
    touch "$STATE/default-site-moved"
fi
cat > "$NGX" <<EOF
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    location /.well-known/acme-challenge/ { root /var/www/html; }
    include $SNIP;
}
EOF
nginx -t >/dev/null 2>&1 || { say "nginx config test failed. Undoing."; nginx -t 2>&1 | tail -3; remove_all; exit 1; }
systemctl enable --now nginx >/dev/null 2>&1
systemctl reload nginx >/dev/null 2>&1

say "getting the certificate for $DOMAIN ..."
if ! certbot certonly --webroot -w /var/www/html -d "$DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email >/tmp/ssh-ws-certbot.log 2>&1; then
    say "certificate was not issued (see /tmp/ssh-ws-certbot.log). Undoing."; tail -5 /tmp/ssh-ws-certbot.log
    remove_all; exit 1
fi
mkdir -p /etc/letsencrypt/renewal-hooks/deploy
printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/ssh-ws-reload.sh
chmod 755 /etc/letsencrypt/renewal-hooks/deploy/ssh-ws-reload.sh

cat >> "$NGX" <<EOF

server {
    listen $TLSPORT ssl default_server;
    listen [::]:$TLSPORT ssl default_server;
    server_name _;
    ssl_certificate     /etc/letsencrypt/live/$DOMAIN/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/$DOMAIN/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    include $SNIP;
}
EOF
nginx -t >/dev/null 2>&1 || { say "nginx config test failed after adding TLS. Undoing."; nginx -t 2>&1 | tail -3; remove_all; exit 1; }

# 5) bridge up, nginx reloaded
systemctl daemon-reload
systemctl enable --now ssh-ws-bridge.service >/dev/null 2>&1
systemctl reload nginx >/dev/null 2>&1
if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
    ufw allow 80/tcp >/dev/null 2>&1; ufw allow $TLSPORT/tcp >/dev/null 2>&1
fi

# 6) a test user (password login for this user only, even if the server disables it globally)
PW=$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 12)
getent group "$GROUP" >/dev/null || groupadd "$GROUP"
id "$TESTUSER" >/dev/null 2>&1 || useradd -m -s /usr/sbin/nologin -G "$GROUP" "$TESTUSER"
usermod -aG "$GROUP" "$TESTUSER" >/dev/null 2>&1
echo "$TESTUSER:$PW" | chpasswd
enable_password_login || say "warning: could not enable password login for the test user (sshd -t failed)"
sleep 1

# 7) real end-to-end test, then the field values
T1=$(e2e_test "$DOMAIN" tls)
T2=$(e2e_test "$DOMAIN" plain)
say ""
say "end-to-end TLS $TLSPORT:  $T1"
say "end-to-end plain 80: $T2"
case "$T1" in *"101=yes ssh_banner=yes"*) ;; *) say "the TLS test did not pass. Check with: bash ssh-ws.sh --check   Undo: bash ssh-ws.sh --remove";; esac
print_values "$TESTUSER" "$PW"
say "more users: bash ssh-ws.sh --adduser"
say "status: bash ssh-ws.sh --check        undo: bash ssh-ws.sh --remove"
