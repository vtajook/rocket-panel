#!/bin/bash
# udpgw on every CPU core.
#
# badvpn-udpgw is single-threaded: all customers' UDP shares one core. NetMod & co only know the one port
# (7300), so instead of giving customers new ports we start N workers on internal ports (7310..) and let
# iptables (nat OUTPUT, loopback only) spread every NEW connection to the front port across them.
# One customer connection always stays on one worker, so nothing changes for the app.
#
#   bash udpgw-lb.sh            install / refresh (idempotent)
#   bash udpgw-lb.sh --remove   undo everything, the original videocall service is untouched
#   N=4 bash udpgw-lb.sh        force the number of workers (default: CPU cores, 2..8)
set -u

BASE=7310
LB_MARK="${LB_MARK:-/var/lib/rocket-lb-v2}"
UD="${UNITDIR:-/etc/systemd/system}"
UNIT="$UD/videocall.service"
RULES="${RULES:-/usr/local/sbin/udpgw-lb-rules}"

[ "${TESTMODE:-}" = 1 ] || [ "$(id -u)" = 0 ] || { echo "run as root"; exit 1; }
command -v iptables >/dev/null || { echo "iptables is missing"; exit 1; }

# the front port customers use = the port the panel's videocall service listens on
FRONT=$(grep -o '127.0.0.1:[0-9]*' "$UNIT" 2>/dev/null | head -1 | cut -d: -f2)
FRONT=${FRONT:-7300}

N=${N:-$(nproc 2>/dev/null || echo 2)}
[ "$N" -lt 2 ] && N=2
[ "$N" -gt 8 ] && N=8

remove_all() {
    systemctl disable --now udpgw-lb.service >/dev/null 2>&1
    iptables -t nat -D OUTPUT -d 127.0.0.1 -p tcp --dport "$FRONT" -j UDPGW_LB 2>/dev/null
    iptables -t nat -F UDPGW_LB 2>/dev/null
    iptables -t nat -X UDPGW_LB 2>/dev/null
    for i in 0 1 2 3 4 5 6 7; do
        systemctl disable --now "udpgw-w@$((BASE + i))" >/dev/null 2>&1
    done
    rm -f "$UD"/udpgw-lb.service "$UD"/udpgw-w@.service "$RULES"
    systemctl daemon-reload
}

if [ "${1:-}" = "--remove" ]; then
    remove_all
    mkdir -p "$(dirname "$LB_MARK")"; date +%F > "$LB_MARK"
    echo "removed: udpgw is back to the single videocall instance on $FRONT"
    exit 0
fi

[ -x "${BIN:-/usr/local/bin/badvpn-udpgw}" ] || { echo "badvpn-udpgw is not installed"; exit 1; }
id videocall >/dev/null 2>&1 || { echo "user videocall is missing"; exit 1; }

# clean slate (workers of an earlier, bigger run included), then build
remove_all

cat > "$UD"/udpgw-w@.service <<'EOF'
[Unit]
Description=udpgw worker on port %i
After=network.target

[Service]
ExecStart=/usr/local/bin/badvpn-udpgw --loglevel none --listen-addr 127.0.0.1:%i --max-clients 999
User=videocall
Restart=always
RestartSec=1

[Install]
WantedBy=multi-user.target
EOF

# the rule script: a UDPGW_LB chain with the cascade 1/N, 1/(N-1), ... 1 (equal share per worker)
cat > "$RULES" <<EOF
#!/bin/sh
iptables -t nat -N UDPGW_LB 2>/dev/null
iptables -t nat -F UDPGW_LB
i=0
while [ \$i -lt $N ]; do
    left=\$(( $N - i ))
    port=\$(( $BASE + i ))
    if [ \$left -gt 1 ]; then
        p=\$(awk "BEGIN{printf \"%.5f\", 1/\$left}")
        iptables -t nat -A UDPGW_LB -p tcp -m statistic --mode random --probability \$p -j DNAT --to-destination 127.0.0.1:\$port
    else
        iptables -t nat -A UDPGW_LB -p tcp -j DNAT --to-destination 127.0.0.1:\$port
    fi
    i=\$(( i + 1 ))
done
iptables -t nat -C OUTPUT -d 127.0.0.1 -p tcp --dport $FRONT -j UDPGW_LB 2>/dev/null \\
    || iptables -t nat -A OUTPUT -d 127.0.0.1 -p tcp --dport $FRONT -j UDPGW_LB
EOF
chmod 755 "$RULES"

cat > "$UD"/udpgw-lb.service <<EOF
[Unit]
Description=spread udpgw connections over its workers
After=network.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$RULES

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
i=0
while [ "$i" -lt "$N" ]; do
    systemctl enable --now "udpgw-w@$((BASE + i))" >/dev/null 2>&1
    i=$((i + 1))
done
systemctl enable --now udpgw-lb.service >/dev/null 2>&1

sleep 2
GOT=$(iptables -t nat -S UDPGW_LB 2>/dev/null | grep -c DNAT)
if [ "$GOT" != "$N" ]; then
    echo "FAILED: $GOT of $N spread rules were created. Undoing; udpgw keeps running as a single instance."
    remove_all
    exit 1
fi
echo "workers: $N (ports $BASE..$((BASE + N - 1))), front port: $FRONT"
for i in $(seq 0 $((N - 1))); do
    printf 'worker %s: %s\n' "$((BASE + i))" "$(systemctl is-active "udpgw-w@$((BASE + i))")"
done
iptables -t nat -L OUTPUT -n | grep -c UDPGW_LB | sed 's/^/front rule present: /'
mkdir -p "$(dirname "$LB_MARK")"; date +%F > "$LB_MARK"
echo "undo any time:  bash udpgw-lb.sh --remove"
