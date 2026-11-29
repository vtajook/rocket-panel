#!/bin/bash
# google-egress — make NEW connections to Google's address ranges leave through one chosen local IPv4
# of this server (the one Google does not block), and leave everything else exactly as it is.
#
#   bash google-egress.sh 141.94.36.27      install (the address must already be on this server)
#   bash google-egress.sh --check           status
#   bash google-egress.sh --remove          undo everything
#
# It adds one nft table (gegress) at a priority that runs before other masquerade rules, with an SNAT
# only for destinations in Google's published ranges. Replies to connections that came IN are never
# touched (NAT applies to new connections only). A systemd unit re-applies it after a reboot.
set -u

UNITDIR="${GE_UNITDIR:-/etc/systemd/system}"
DIR="${GE_DIR:-/etc/google-egress}"
UNIT="$UNITDIR/google-egress.service"
say() { printf '%s\n' "$*"; }

remove_all() {
    systemctl disable --now google-egress.service >/dev/null 2>&1
    nft delete table ip gegress >/dev/null 2>&1
    rm -f "$UNIT"
    rm -rf "$DIR"
    systemctl daemon-reload >/dev/null 2>&1
}

case "${1:-}" in
--remove)
    remove_all
    say "removed: Google traffic leaves exactly like before"
    exit 0 ;;
--check)
    nft list table ip gegress >/dev/null 2>&1 && say "rules: present" || say "rules: absent"
    [ -f "$DIR/ip" ] && say "egress ip: $(cat "$DIR/ip")"
    say "gemini from this server now: $(curl -4 -s -m 8 -o /dev/null -w '%{http_code}' https://gemini.google.com/app)"
    say "flow from this server now:   $(curl -4 -s -m 8 -o /dev/null -w '%{http_code}' https://flow.google.com/)"
    exit 0 ;;
esac

SRC="${1:-}"
[ "${GE_TEST:-}" = 1 ] || [ "$(id -u)" = 0 ] || { say "run as root"; exit 1; }
[[ "$SRC" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || { say "usage: bash google-egress.sh <local-ipv4>   (or --check / --remove)"; exit 1; }
command -v nft >/dev/null || { say "nft is missing"; exit 1; }
command -v python3 >/dev/null || { say "python3 is missing"; exit 1; }
if [ "${GE_TEST:-}" != 1 ]; then
    ip -4 -o addr show | awk '{print $4}' | cut -d/ -f1 | grep -qx "$SRC" || { say "$SRC is not an address of this server. Nothing was changed."; exit 1; }
    # the address must really work as a source before anything is redirected to it
    CODE=$(curl -4 -s -m 10 --interface "$SRC" -o /dev/null -w '%{http_code}' https://www.google.com/generate_204)
    [ "$CODE" = 204 ] || { say "$SRC cannot reach Google (code: $CODE). Nothing was changed."; exit 1; }
fi

RANGES=$(curl -fsS -m 20 https://www.gstatic.com/ipranges/goog.json 2>/dev/null | python3 -c '
import json,sys
try:
    d=json.load(sys.stdin)
    print(", ".join(sorted({p["ipv4Prefix"] for p in d["prefixes"] if "ipv4Prefix" in p})))
except Exception:
    pass')
[ -n "$RANGES" ] || RANGES="142.250.0.0/15, 172.217.0.0/16, 216.58.192.0/19, 74.125.0.0/16, 173.194.0.0/16, 209.85.128.0/17, 64.233.160.0/19"

remove_all
mkdir -p "$DIR"
echo "$SRC" > "$DIR/ip"
cat > "$DIR/rules.nft" <<EOF
table ip gegress
delete table ip gegress
table ip gegress {
    set g { type ipv4_addr; flags interval; elements = { $RANGES } }
    chain post {
        type nat hook postrouting priority srcnat - 10; policy accept;
        ip daddr @g meta l4proto { tcp, udp } snat to $SRC
    }
}
EOF

nft -c -f "$DIR/rules.nft" || { say "the nft rules did not validate. Nothing was changed."; remove_all; exit 1; }

cat > "$UNIT" <<EOF
[Unit]
Description=Google traffic leaves through $SRC
After=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/sbin/nft -f $DIR/rules.nft
ExecStop=/bin/sh -c 'nft delete table ip gegress 2>/dev/null; true'

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now google-egress.service >/dev/null 2>&1
sleep 1
nft list table ip gegress >/dev/null 2>&1 || { say "FAILED to apply. Undoing."; remove_all; exit 1; }

G=$(curl -4 -s -m 8 -o /dev/null -w '%{http_code}' https://gemini.google.com/app)
say "OK: Google-bound traffic now leaves through $SRC"
say "gemini from this server: $G   (200 = open)"
say "status: bash google-egress.sh --check      undo: bash google-egress.sh --remove"
