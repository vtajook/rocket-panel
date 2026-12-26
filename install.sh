#!/bin/bash
# Rocket Panel — install / update / change panel login / uninstall
#   bash <(curl -Ls https://raw.githubusercontent.com/vtajook/rocket-panel/main/install.sh)
# Non-interactive:  rocket-panel --update   (panel files only, nothing else is touched)

REPO="vtajook/rocket-panel"
BRANCH="main"
WEB="/var/www/html"
PANEL="$WEB/panel"
TOOL="/usr/local/sbin/rocket-panel"
SUDOERS="/etc/sudoers.d/rocket-panel"
DB_NAME="RocketSSH"
DB_PREFIX="cp_"

red()   { printf "\e[31m%s\e[0m\n" "$*"; }
green() { printf "\e[32m%s\e[0m\n" "$*"; }
yellow(){ printf "\e[33m%s\e[0m\n" "$*"; }

need_root() {
    if [ "$EUID" -ne 0 ]; then
        red "Run as root:  sudo bash $0"
        exit 1
    fi
}

env_get() { grep -E "^$1=" "$PANEL/.env" 2>/dev/null | head -1 | cut -d= -f2-; }
env_set() {
    local k="$1" v="$2"
    if grep -qE "^$k=" "$PANEL/.env"; then
        sed -i "s|^$k=.*|$k=$v|" "$PANEL/.env"
    else
        echo "$k=$v" >> "$PANEL/.env"
    fi
}

is_installed() { [ -f "$PANEL/.env" ] && [ -f "$PANEL/index.php" ]; }

valid_port() { [[ "$1" =~ ^[0-9]+$ ]] && [ "$1" -ge 1 ] && [ "$1" -le 65535 ]; }

ask() { # ask VAR "text" default   (inner names are prefixed so a caller's variable can never be shadowed)
    local __v="$1" __t="$2" __d="$3" __a
    read -r -p "$__t [$__d]: " __a || exit 1
    printf -v "$__v" '%s' "${__a:-$__d}"
}

ask_port() { # ask_port VAR "text" default
    local __v="$1" __p
    while true; do
        ask __p "$2" "$3"
        if valid_port "$__p"; then printf -v "$__v" '%s' "$__p"; return; fi
        red "Invalid port"
    done
}

port_in_use_by_other() { # port, allowed process pattern
    ss -ltnp 2>/dev/null | awk -v p=":$1\$" '$4 ~ p' | grep -vqE "$2" && return 0
    return 1
}

# the port sshd really listens on (empty when unknown); prefers the wanted one when sshd has several
sshd_real_port() { # $1 = preferred
    local all; all=$(ss -ltnp 2>/dev/null | awk '/"sshd"/ {n=split($4,a,":"); print a[n]}' | sort -un)
    [ -z "$all" ] && return 0
    echo "$all" | grep -qx "$1" && { echo "$1"; return 0; }
    echo "$all" | head -1
}

# PORT_SSH = port given to customers (links); PORT_SSH_LOCAL = port sshd really listens on (used to see who is online).
# They differ when stunnel/another wrapper owns the public port and forwards to sshd.
sync_local_port() {
    local pub real; pub=$(env_get PORT_SSH); real=$(sshd_real_port "$pub")
    if [ -n "$real" ] && [ -n "$pub" ] && [ "$real" != "$pub" ]; then
        env_set PORT_SSH_LOCAL "$real"
        echo "sshd listens on $real, customers connect on $pub (PORT_SSH_LOCAL=$real)"
    else
        sed -i '/^PORT_SSH_LOCAL=/d' "$PANEL/.env" 2>/dev/null
    fi
}

# ---------------------------------------------------------------- code download
fetch_code() {
    TMP=$(mktemp -d)
    green "Downloading latest version from GitHub..."
    if ! curl -fsSL "https://codeload.github.com/$REPO/tar.gz/refs/heads/$BRANCH" -o "$TMP/src.tgz"; then
        red "Download failed"; rm -rf "$TMP"; return 1
    fi
    tar -xzf "$TMP/src.tgz" -C "$TMP" || { red "Archive is broken"; rm -rf "$TMP"; return 1; }
    SRC=$(find "$TMP" -maxdepth 1 -mindepth 1 -type d | head -1)
    if [ ! -f "$SRC/panel/index.php" ]; then red "Unexpected archive layout"; rm -rf "$TMP"; return 1; fi
    PHPBIN=$(command -v php7.4 || command -v php)
    if [ -n "$PHPBIN" ]; then
        local bad=0
        while IFS= read -r f; do
            "$PHPBIN" -l "$f" >/dev/null 2>&1 || { red "Syntax error in downloaded $f"; bad=1; }
        done < <(find "$SRC/panel/app" -name '*.php' | head -400)
        [ $bad -eq 1 ] && { rm -rf "$TMP"; return 1; }
    fi
    return 0
}

# copy code only: .env, storage, banner and everything the panel generated stay as they are
deploy_code() {
    mkdir -p "$PANEL" "$WEB/account" "$WEB/bot"
    (cd "$SRC/panel" && tar cf - --exclude=./.env --exclude=./.env.example --exclude=./storage --exclude=./banner.txt .) | (cd "$PANEL" && tar xf -)
    (cd "$SRC/account" && tar cf - .) | (cd "$WEB/account" && tar xf -)
    (cd "$SRC/bot" && tar cf - .) | (cd "$WEB/bot" && tar xf -)
    cp -f "$SRC/index.php" "$WEB/index.php" 2>/dev/null
    rm -rf "$WEB/decoy" "$PANEL/storage/fake_site.txt"   # the built-in decoy site was removed
    for d in cache debug logs sessions temp; do mkdir -p "$PANEL/storage/$d"; done
    [ -f "$PANEL/storage/.htaccess" ] || cp "$SRC/panel/storage/.htaccess" "$PANEL/storage/.htaccess" 2>/dev/null
    touch "$PANEL/banner.txt"
    [ -f "$PANEL/.env" ] || cp "$SRC/panel/.env.example" "$PANEL/.env"
    # force the module to re-check its tables on next request (new migrations)
    rm -f "$PANEL/storage/agency_schema.ver"
    chown -R www-data:www-data "$PANEL" "$WEB/account" "$WEB/bot" "$WEB/index.php" 2>/dev/null
    install -m 0755 "$SRC/install.sh" "$TOOL.new" && mv -f "$TOOL.new" "$TOOL"
    [ -f "$SRC/tools/udpgw-lb.sh" ] && install -m 0755 "$SRC/tools/udpgw-lb.sh" /usr/local/sbin/rocket-udpgw-lb
}

# ---------------------------------------------------------------- system pieces
install_packages() {
    export DEBIAN_FRONTEND=noninteractive
    local need=0
    command -v php7.4 >/dev/null 2>&1 || need=1
    command -v apache2 >/dev/null 2>&1 || need=1
    command -v mysql >/dev/null 2>&1 || need=1
    if [ $need -eq 1 ]; then
        apt-get update -y
        apt-get install -y software-properties-common curl unzip net-tools lsof cron openssl
        add-apt-repository -y ppa:ondrej/php
        apt-get update -y
        apt-get install -y apache2 mariadb-server php7.4 php7.4-cli php7.4-mysql php7.4-xml php7.4-curl php7.4-mbstring libapache2-mod-php7.4
    fi
    for m in php7.4 rewrite; do a2enmod "$m" >/dev/null 2>&1; done
    grep -qx "/usr/sbin/nologin" /etc/shells || echo "/usr/sbin/nologin" >> /etc/shells
    grep -qx "/bin/false" /etc/shells || echo "/bin/false" >> /etc/shells
    systemctl enable --now mariadb >/dev/null 2>&1
    systemctl enable --now cron >/dev/null 2>&1
}

configure_sudoers() {
    cat > "$SUDOERS.new" <<'EOF'
www-data ALL=(ALL:ALL) NOPASSWD: /usr/sbin/adduser, /usr/sbin/userdel, /usr/bin/passwd
www-data ALL=(ALL:ALL) NOPASSWD: /usr/bin/kill, /usr/bin/killall, /usr/bin/pkill, /usr/bin/pgrep, /usr/bin/timeout
www-data ALL=(ALL:ALL) NOPASSWD: /usr/bin/lsof, /usr/sbin/lsof, /usr/bin/ss, /usr/bin/netstat
www-data ALL=(ALL:ALL) NOPASSWD: /usr/bin/sed, /usr/bin/rm, /usr/bin/mysqldump
www-data ALL=(ALL:ALL) NOPASSWD: /usr/bin/systemctl restart sshd, /usr/bin/systemctl restart ssh, /usr/bin/systemctl daemon-reload, /usr/bin/systemctl restart videocall, /usr/bin/systemctl reboot
www-data ALL=(ALL:ALL) NOPASSWD: /usr/local/sbin/rocket-panel --update, /usr/local/sbin/rocket-sshport
www-data ALL=(ALL:ALL) NOPASSWD: /usr/sbin/tc, /sbin/tc
EOF
    chmod 440 "$SUDOERS.new"
    if visudo -cf "$SUDOERS.new" >/dev/null 2>&1; then
        mv -f "$SUDOERS.new" "$SUDOERS"
    else
        red "sudoers check failed; leaving the existing sudo rules untouched"
        rm -f "$SUDOERS.new"
    fi
}

configure_apache() { # $1 = new panel port, $2 = old port (may be empty)
    local port="$1" old="$2" conf
    # panel already served by an existing vhost? only move the port if it changed
    conf=$(grep -rlE "DocumentRoot[[:space:]]+$PANEL" /etc/apache2/sites-enabled/ 2>/dev/null | head -1)
    if [ -n "$conf" ]; then
        if [ -n "$old" ] && [ "$old" != "$port" ]; then
            cp -a /etc/apache2/ports.conf /etc/apache2/ports.conf.rocket.bak
            cp -a "$(readlink -f "$conf")" "$(readlink -f "$conf").rocket.bak"
            sed -i -E "s/\*:$old\b/*:$port/g" "$(readlink -f "$conf")"
            sed -i -E "s/^Listen[[:space:]]+$old\$/Listen $port/" /etc/apache2/ports.conf
        fi
        grep -qE "^Listen[[:space:]]+$port\$" /etc/apache2/ports.conf || echo "Listen $port" >> /etc/apache2/ports.conf
    else
        cat > /etc/apache2/sites-available/rocket-panel.conf <<EOF
<VirtualHost *:$port>
    ServerAdmin webmaster@localhost
    DocumentRoot $PANEL
    ErrorLog \${APACHE_LOG_DIR}/rocket-error.log
    CustomLog \${APACHE_LOG_DIR}/rocket-access.log combined
    <Directory $PANEL>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
EOF
        grep -qE "^Listen[[:space:]]+$port\$" /etc/apache2/ports.conf || echo "Listen $port" >> /etc/apache2/ports.conf
        a2ensite rocket-panel >/dev/null 2>&1
    fi
    if apache2ctl configtest >/dev/null 2>&1; then
        systemctl reload apache2 2>/dev/null || systemctl restart apache2
    else
        red "Apache config test failed:"; apache2ctl configtest
        [ -f /etc/apache2/ports.conf.rocket.bak ] && cp -f /etc/apache2/ports.conf.rocket.bak /etc/apache2/ports.conf
        return 1
    fi
}

configure_ssh_port() { # $1 = wanted port
    local want="$1" cur
    cur=$(grep -E "^[[:space:]]*Port[[:space:]]+[0-9]+" /etc/ssh/sshd_config | head -1 | awk '{print $2}')
    cur=${cur:-22}
    if [ "$cur" = "$want" ]; then
        echo "SSH port is already $want (sshd not touched)"
        return 0
    fi
    yellow "Changing SSH port $cur -> $want (existing connections stay up)"
    cp -a /etc/ssh/sshd_config "/etc/ssh/sshd_config.rocket.$(date +%s).bak"
    if grep -qE "^[[:space:]]*Port[[:space:]]+[0-9]+" /etc/ssh/sshd_config; then
        sed -i -E "0,/^[[:space:]]*Port[[:space:]]+[0-9]+/s//Port $want/" /etc/ssh/sshd_config
    else
        echo "Port $want" >> /etc/ssh/sshd_config
    fi
    if sshd -t; then
        systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null
        sleep 1
        ss -ltn | grep -q ":$want " || yellow "sshd is not listening on $want yet. On Ubuntu 24.04 you may need: systemctl disable --now ssh.socket && systemctl restart ssh"
    else
        red "sshd config test failed, restoring"
        cp -f "$(ls -t /etc/ssh/sshd_config.rocket.*.bak | head -1)" /etc/ssh/sshd_config
    fi
}

install_udpgw() { # $1 = port
    local port="$1" unit=/etc/systemd/system/videocall.service
    if [ ! -x /usr/local/bin/badvpn-udpgw ]; then
        apt-get install -y git cmake make gcc >/dev/null 2>&1
        rm -rf /tmp/badvpn && git clone --depth 1 https://github.com/ambrop72/badvpn.git /tmp/badvpn \
            && mkdir -p /tmp/badvpn/build && cd /tmp/badvpn/build \
            && cmake .. -DBUILD_NOTHING_BY_DEFAULT=1 -DBUILD_UDPGW=1 >/dev/null \
            && make >/dev/null && cp udpgw/badvpn-udpgw /usr/local/bin/ ; cd /
    fi
    id videocall >/dev/null 2>&1 || useradd -m videocall
    if [ -f "$unit" ] && grep -q "127.0.0.1:$port " "$unit"; then
        echo "UDPGW already on $port (not restarted)"
        systemctl is-active --quiet videocall || systemctl start videocall
        return 0
    fi
    cat > "$unit" <<EOF
[Unit]
Description=UDP forwarding for badvpn-tun2socks
After=nss-lookup.target

[Service]
ExecStart=/usr/local/bin/badvpn-udpgw --loglevel none --listen-addr 127.0.0.1:$port --max-clients 999
User=videocall

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
    systemctl enable videocall >/dev/null 2>&1
    systemctl restart videocall
}

php_hash() { PW="$1" php -r 'echo password_hash(getenv("PW"), PASSWORD_BCRYPT);'; }

# run SQL given on stdin with the panel's own database login
db_run() {
    local u p
    u=$(env_get DB_USERNAME); p=$(env_get DB_PASSWORD)
    MYSQL_PWD="$p" mysql -u"$u" "$DB_NAME"
}

setup_database() { # $1 admin user, $2 admin pass, $3 ssh port, $4 udp port
    local au="$1" ap="$2" sp="$3" up="$4" dbpass hash now
    hash=$(php_hash "$ap"); now=$(date +%s)
    if [ -z "$(env_get DB_USERNAME)" ] || [ "$(env_get DB_USERNAME)" = "root" ] || ! echo "select 1" | db_run >/dev/null 2>&1; then
        # first install (or the .env has no working login): create a database and a limited user
        dbpass=$(openssl rand -hex 12)
        mysql -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4;"
        mysql -e "CREATE USER IF NOT EXISTS 'rocket_user'@'localhost' IDENTIFIED BY '$dbpass';"
        mysql -e "ALTER USER 'rocket_user'@'localhost' IDENTIFIED BY '$dbpass';"
        mysql -e "GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO 'rocket_user'@'localhost'; FLUSH PRIVILEGES;"
        env_set DB_HOST localhost
        env_set DB_DATABASE "$DB_NAME"
        env_set DB_USERNAME rocket_user
        env_set DB_PASSWORD "$dbpass"
    fi
    DB_NAME=$(env_get DB_DATABASE)
    local has
    has=$(echo "SHOW TABLES LIKE '${DB_PREFIX}admins'" | db_run | wc -l)
    if [ "$has" -eq 0 ]; then
        echo "Creating tables..."
        db_run < "$PANEL/assets/backup/db.sql"
        {
            echo "INSERT INTO ${DB_PREFIX}admins (username,password,fullname,role,credit,is_active,ctime,utime) VALUES ('$au','$hash','modir','admin','0','1','$now','0');"
            echo "INSERT INTO ${DB_PREFIX}settings (name,value) VALUES ('ssh_port','$sp'),('udp_port','$up'),('app_version','2.0'),('calc_traffic','1');"
        } | db_run
    else
        echo "Existing database found: users and settings are kept."
        {
            echo "UPDATE ${DB_PREFIX}settings SET value='$sp' WHERE name='ssh_port';"
            echo "UPDATE ${DB_PREFIX}settings SET value='$up' WHERE name='udp_port';"
        } | db_run
        if [ -n "$au" ]; then set_admin_login "$au" "$ap"; fi
    fi
}

set_admin_login() { # $1 user $2 pass  (first admin only; resellers are never touched)
    local hash id
    hash=$(php_hash "$2")
    id=$(echo "SELECT id FROM ${DB_PREFIX}admins WHERE role='admin' ORDER BY id LIMIT 1" | db_run | tail -1)
    [ -z "$id" ] && { red "No admin account found"; return 1; }
    echo "UPDATE ${DB_PREFIX}admins SET username='$1', password='$hash' WHERE id=$id;" | db_run
    # sign out every open admin session of this account if the module knows about it
    echo "UPDATE ${DB_PREFIX}admins SET token_ver=token_ver+1 WHERE id=$id;" | db_run 2>/dev/null
}

configure_cron() { # $1 panel port
    local port="$1" f="$WEB/cronjob.sh"
    # the loop script is rewritten only when missing or pointing to another port
    if [ ! -f "$f" ] || ! grep -q "127.0.0.1:$port/cron/master" "$f" || ! grep -q "rocket-cron-v2" "$f"; then
        cat > "$f" <<EOF
#!/bin/bash
# rocket-cron-v2: one run at a time (a slow run can no longer pile up parallel requests)
curlUrl="http://127.0.0.1:$port/cron/master"
lockfile="/tmp/call_url.lock"
if [ -e "\$lockfile" ] && kill -0 "\$(cat \$lockfile 2>/dev/null)" 2>/dev/null; then
    exit 1
fi
echo \$\$ > "\$lockfile"
trap 'rm -f "\$lockfile"' EXIT
while true; do
    curl -s -m 25 -o /dev/null "\$curlUrl"
    sleep 3
done
EOF
        chmod +x "$f"
        pkill -f "$f" 2>/dev/null
        rm -f /tmp/call_url.lock
    fi
    (crontab -l 2>/dev/null | grep -v "cronjob.sh"; echo "* * * * * $f") | crontab -
}

# ---------------------------------------------------------------- speed / memory
configure_perf() {
    # PHP opcache (compiled code stays in memory) -- the default is small and re-checks files every 2s
    local d
    for d in /etc/php/7.4/apache2/conf.d /etc/php/7.4/cli/conf.d; do
        [ -d "$d" ] || continue
        cat > "$d/99-rocket.ini" <<'EOF'
opcache.enable=1
opcache.memory_consumption=96
opcache.interned_strings_buffer=8
opcache.max_accelerated_files=4000
opcache.validate_timestamps=1
opcache.revalidate_freq=30
realpath_cache_size=1M
realpath_cache_ttl=300
EOF
    done
    # opcache is useless for the one-shot CLI
    [ -f /etc/php/7.4/cli/conf.d/99-rocket.ini ] && sed -i 's/^opcache.enable=1/opcache.enable=0/' /etc/php/7.4/cli/conf.d/99-rocket.ini

    # Apache: compress + cache the panel's static files, keep idle connections short, cap workers
    a2enmod deflate expires headers >/dev/null 2>&1
    cat > /etc/apache2/conf-available/rocket-perf.conf <<'EOF'
KeepAlive On
KeepAliveTimeout 3
MaxKeepAliveRequests 200
Timeout 60
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css application/javascript text/javascript application/json image/svg+xml
</IfModule>
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType text/css "access plus 7 days"
    ExpiresByType application/javascript "access plus 7 days"
    ExpiresByType text/javascript "access plus 7 days"
    ExpiresByType image/png "access plus 30 days"
    ExpiresByType image/svg+xml "access plus 30 days"
    ExpiresByType font/woff2 "access plus 30 days"
    ExpiresByType application/font-woff2 "access plus 30 days"
</IfModule>
<IfModule mpm_prefork_module>
    StartServers 2
    MinSpareServers 2
    MaxSpareServers 6
    MaxRequestWorkers 60
    MaxConnectionsPerChild 1000
</IfModule>
EOF
    a2enconf rocket-perf >/dev/null 2>&1
    if apache2ctl configtest >/dev/null 2>&1; then
        systemctl reload apache2 2>/dev/null || true     # graceful: running requests finish, SSH users untouched
    else
        a2disconf rocket-perf >/dev/null 2>&1
        rm -f /etc/apache2/conf-available/rocket-perf.conf
    fi
}

# ---------------------------------------------------------------- stability defaults
SYSCTL_CONF="${SYSCTL_CONF:-/etc/sysctl.conf}"
SYSCTL_DIR="${SYSCTL_DIR:-/etc/sysctl.d}"
SSHD_CONF="${SSHD_CONF:-/etc/ssh/sshd_config}"

# TCP settings for SSH tunnels over lossy mobile networks:
#  - big socket buffers, no slow-start restart after a silent moment, linear (not doubling) retransmit
#    timers for thin streams such as an SSH session. The congestion control (BBR + fq) is set by configure_bbr.
configure_net() {
    mkdir -p "$SYSCTL_DIR"
    cat > "$SYSCTL_DIR/99-ssh-vpn-buffers.conf" <<'EOF'
# Rocket: SSH tunnels over lossy mobile networks
net.core.rmem_default = 262144
net.core.wmem_default = 262144
net.core.rmem_max = 16777216
net.core.wmem_max = 16777216
net.ipv4.tcp_rmem = 4096 87380 16777216
net.ipv4.tcp_wmem = 4096 65536 16777216
net.ipv4.tcp_slow_start_after_idle = 0
net.ipv4.tcp_thin_linear_timeouts = 1
EOF
    # only this file: a full "sysctl --system" would also re-read sysctl.conf
    sysctl -p "$SYSCTL_DIR/99-ssh-vpn-buffers.conf" >/dev/null 2>&1
}

# sshd: survive reconnect storms (MaxStartups, LoginGraceTime) and free really dead sessions without cutting
# sessions that are only stalled for a while (ClientAlive: 30 s x 4 = 2 minutes without any answer)
configure_sshd_tuning() {
    local changed=0
    if ! grep -q "^# rocket-ssh-tuning" "$SSHD_CONF"; then
        cp -a "$SSHD_CONF" "$SSHD_CONF.rocket-tuning.bak"
        sed -i -E '/^[[:space:]]*(MaxStartups|LoginGraceTime|ClientAliveInterval|ClientAliveCountMax)[[:space:]]/d' "$SSHD_CONF"
        { printf "# rocket-ssh-tuning\nMaxStartups 2000:30:4000\nLoginGraceTime 20\nClientAliveInterval 30\nClientAliveCountMax 4\n\n"; cat "$SSHD_CONF"; } > "$SSHD_CONF.new"
        cat "$SSHD_CONF.new" > "$SSHD_CONF"
        rm -f "$SSHD_CONF.new"
        changed=1
    elif grep -qE '^ClientAliveInterval 15$' "$SSHD_CONF" && grep -qE '^ClientAliveCountMax 3$' "$SSHD_CONF"; then
        # the old 15 s x 3 values cut sessions that were only silent for 45 s: 30 s x 4 (any other value is left alone)
        cp -a "$SSHD_CONF" "$SSHD_CONF.rocket-tuning.bak"
        sed -i -E 's/^ClientAliveInterval 15$/ClientAliveInterval 30/; s/^ClientAliveCountMax 3$/ClientAliveCountMax 4/' "$SSHD_CONF"
        changed=1
    fi
    if [ "$changed" = 1 ]; then
        if sshd -t; then
            systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null
        else
            red "sshd test failed, restoring"
            cp -f "$SSHD_CONF.rocket-tuning.bak" "$SSHD_CONF"
        fi
    fi
}

# marker: the network / sshd tuning above has been applied by an installer of this version
NET_MARK="${NET_MARK:-/var/lib/rocket-net-v1}"
touch_net_mark() { mkdir -p "$(dirname "$NET_MARK")"; date +%F > "$NET_MARK"; }

# panel update: bring an existing server to the same tuning once (never again, so later hand edits stay)
migrate_net_once() {
    [ -f "$NET_MARK" ] && return 0
    configure_net
    configure_sshd_tuning
    touch_net_mark
}

# QUIC (UDP 443) through udpgw: measured on a live server it was 99% of all UDP and kept the single-threaded
# udpgw at 100% of one core (load 10 -> 1.4 after blocking it). Apps fall back to TCP on their own.
QUIC_MARK="${QUIC_MARK:-/var/lib/rocket-quic-v1}"
QUIC_RULE="OUTPUT -p udp --dport 443 -m owner --uid-owner videocall -j REJECT"
configure_quic_block() {
    command -v iptables >/dev/null 2>&1 || return 0
    id videocall >/dev/null 2>&1 || return 0
    [ -f /etc/systemd/system/videocall.service ] || return 0
    mkdir -p /etc/systemd/system/videocall.service.d
    printf '[Service]\nExecStartPre=+/bin/sh -c "iptables -C %s || iptables -I %s"\n' "$QUIC_RULE" "$QUIC_RULE" \
        > /etc/systemd/system/videocall.service.d/quic.conf
    systemctl daemon-reload
    iptables -C $QUIC_RULE 2>/dev/null || iptables -I $QUIC_RULE
    mkdir -p "$(dirname "$QUIC_MARK")"; date +%F > "$QUIC_MARK"
}

# panel update: once per server (a later hand removal of the rule / drop-in stays removed)
migrate_quic_once() {
    [ -f "$QUIC_MARK" ] && return 0
    configure_quic_block
}

# 2.5.30: servers that got 60 s x 10 from 2.5.28/2.5.29 keep a dead (half-open) session for 10 minutes, and the
# panel's "extra connections" rule then counts that ghost as the oldest one: bring exactly those values to 30 s x 4, once
KA_MARK="${KA_MARK:-/var/lib/rocket-ka-v1}"
migrate_ka_once() {
    [ -f "$KA_MARK" ] && return 0
    if grep -qE '^ClientAliveInterval 60$' "$SSHD_CONF" && grep -qE '^ClientAliveCountMax 10$' "$SSHD_CONF"; then
        cp -a "$SSHD_CONF" "$SSHD_CONF.rocket-ka.bak"
        sed -i -E 's/^ClientAliveInterval 60$/ClientAliveInterval 30/; s/^ClientAliveCountMax 10$/ClientAliveCountMax 4/' "$SSHD_CONF"
        if sshd -t; then
            systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null
        else
            red "sshd test failed, restoring"
            cp -f "$SSHD_CONF.rocket-ka.bak" "$SSHD_CONF"
        fi
    fi
    mkdir -p "$(dirname "$KA_MARK")"; date +%F > "$KA_MARK"
}

# 2.5.33: no PAM / logind session per SSH login. Measured on a live server with ~200 users: UsePAM yes meant one
# systemd "user@" service + (sd-pam) per account (191 of them, ~3 GB RAM) and a busy journal (~0.9 GB); the panel
# never reads auth.log, and expiry is done by removing the account, so PAM account checks are not needed.
LITE_MARK="${LITE_MARK:-/var/lib/rocket-lite-v1}"
SSHD_DROP="${SSHD_DROP:-/etc/ssh/sshd_config.d}"
configure_sshd_lite() {
    local lines="UsePAM no\nLogLevel FATAL\nUseDNS no\nGSSAPIAuthentication no\n" drop="$SSHD_DROP/00-rocket-lite.conf" changed=0
    if grep -qiE '^[[:space:]]*Include[[:space:]]+/etc/ssh/sshd_config\.d/' "$SSHD_CONF"; then
        mkdir -p "$SSHD_DROP"
        printf "# rocket: no PAM session per login (less CPU / RAM)\n$lines" > "$drop"
        changed=1
    elif ! grep -q "^# rocket-ssh-lite" "$SSHD_CONF"; then
        cp -a "$SSHD_CONF" "$SSHD_CONF.rocket-lite.bak"
        sed -i -E '/^[[:space:]]*(UsePAM|LogLevel|UseDNS|GSSAPIAuthentication)[[:space:]]/d' "$SSHD_CONF"
        { printf "# rocket-ssh-lite\n$lines\n"; cat "$SSHD_CONF"; } > "$SSHD_CONF.new"
        cat "$SSHD_CONF.new" > "$SSHD_CONF"
        rm -f "$SSHD_CONF.new"
        changed=1
    fi
    if [ "$changed" = 1 ]; then
        if sshd -t; then
            systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null
        else
            red "sshd test failed, restoring"
            rm -f "$drop"
            [ -f "$SSHD_CONF.rocket-lite.bak" ] && cp -f "$SSHD_CONF.rocket-lite.bak" "$SSHD_CONF"
            return 1
        fi
    fi
    mkdir -p "$(dirname "$LITE_MARK")"; date +%F > "$LITE_MARK"
}

# 2.5.40: logs must never fill the disk / RAM. Measured on a live server with ~1150 online users: sshd wrote
# "error: connect_to <ip> port N: failed" for every unreachable destination of the users' tunnels (auth.log 1.5 GB per
# day) and journald kept 15 GB of journals (one file per user, 2.8 GB RAM). LogLevel FATAL hides those lines; the
# journal lives in RAM only (100 MB), is not split per user, and auth.log is rotated at 200 MB.
# An already set LogLevel VERBOSE (ssh-rec.sh, its own earlier drop-in wins) is not touched.
LOGS_MARK="${LOGS_MARK:-/var/lib/rocket-logs-v1}"
configure_logs() {
    local f changed=0
    for f in "$SSHD_DROP/00-rocket-lite.conf" "$SSHD_CONF"; do
        [ -f "$f" ] || continue
        if grep -qE '^[[:space:]]*LogLevel[[:space:]]+ERROR[[:space:]]*$' "$f"; then
            cp -a "$f" "$f.rocket-logs.bak"
            sed -i -E 's/^([[:space:]]*LogLevel[[:space:]]+)ERROR[[:space:]]*$/\1FATAL/' "$f"
            changed=1
        fi
    done
    if [ "$changed" = 1 ]; then
        if sshd -t 2>/dev/null; then
            systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null
        else
            red "sshd test failed, restoring LogLevel"
            for f in "$SSHD_DROP/00-rocket-lite.conf" "$SSHD_CONF"; do [ -f "$f.rocket-logs.bak" ] && cp -af "$f.rocket-logs.bak" "$f"; done
        fi
    fi
    rm -f "$SSHD_DROP/00-rocket-lite.conf.rocket-logs.bak" "$SSHD_CONF.rocket-logs.bak"

    mkdir -p /etc/systemd/journald.conf.d
    printf '[Journal]\nStorage=volatile\nSplitMode=none\nRuntimeMaxUse=100M\nMaxRetentionSec=1day\nRateLimitIntervalSec=30s\nRateLimitBurst=2000\n' > /etc/systemd/journald.conf.d/rocket.conf
    rm -rf /var/log/journal
    systemctl restart systemd-journald 2>/dev/null

    printf '/var/log/auth.log {\n daily\n maxsize 200M\n rotate 2\n compress\n missingok\n notifempty\n copytruncate\n}\n' > /etc/logrotate.d/rocket-auth-limit
    # an auth.log that is already huge is emptied now (the panel never reads it)
    if [ -f /var/log/auth.log ] && [ "$(stat -c %s /var/log/auth.log 2>/dev/null || echo 0)" -gt 314572800 ]; then
        : > /var/log/auth.log
        rm -f /var/log/auth.log.1
    fi
    mkdir -p "$(dirname "$LOGS_MARK")"; date +%F > "$LOGS_MARK"
}

migrate_logs_once() {
    [ -f "$LOGS_MARK" ] && return 0
    configure_logs
}

# 2.5.41: spread network packet work over all cores (RPS / RFS / XPS). Measured on a live 8-core server with ~570
# online users: one core sat at ~75% (the NIC interrupts land on one CPU) while the others were 65% idle. Only the
# receive-steering masks are set, nothing else of the NIC is changed. Skipped on 1 core and inside containers.
# Undo: systemctl disable --now rocket-net-tune; rm /usr/local/sbin/rocket-net-tune /etc/systemd/system/rocket-net-tune.service
RPS_MARK="${RPS_MARK:-/var/lib/rocket-rps-v1}"
configure_rps() {
    local cpus virt
    cpus=$(nproc 2>/dev/null || echo 1)
    virt=$(systemd-detect-virt 2>/dev/null || echo none)
    mkdir -p "$(dirname "$RPS_MARK")"
    case "$virt" in openvz|lxc|lxc-libvirt|docker|podman|systemd-nspawn) date +%F > "$RPS_MARK"; return 0;; esac
    [ "$cpus" -gt 1 ] || { date +%F > "$RPS_MARK"; return 0; }
    cat > /usr/local/sbin/rocket-net-tune <<'NETTUNE'
#!/bin/sh
# rocket: spread incoming / outgoing packet processing over every CPU core
IF=$(ip -o -4 route show to default | awk '{print $5}' | head -1)
[ -n "$IF" ] || exit 0
CPUS=$(nproc)
[ "$CPUS" -gt 1 ] || exit 0
MASK=$(printf '%x' $(( (1 << CPUS) - 1 )))
Q=$(ls -d /sys/class/net/$IF/queues/rx-* 2>/dev/null | wc -l)
[ "$Q" -gt 0 ] || exit 0
sysctl -qw net.core.rps_sock_flow_entries=32768 2>/dev/null
for q in /sys/class/net/$IF/queues/rx-*; do
    echo "$MASK" > "$q/rps_cpus" 2>/dev/null
    echo $(( 32768 / Q )) > "$q/rps_flow_cnt" 2>/dev/null
done
for q in /sys/class/net/$IF/queues/tx-*; do echo "$MASK" > "$q/xps_cpus" 2>/dev/null; done
exit 0
NETTUNE
    chmod 755 /usr/local/sbin/rocket-net-tune
    cat > /etc/systemd/system/rocket-net-tune.service <<'NETUNIT'
[Unit]
Description=Rocket: spread packet processing over all CPU cores (RPS/RFS)
After=network-online.target
Wants=network-online.target
[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/usr/local/sbin/rocket-net-tune
[Install]
WantedBy=multi-user.target
NETUNIT
    systemctl daemon-reload
    systemctl enable --now rocket-net-tune >/dev/null 2>&1 || yellow "RPS service could not be started (not critical)"
    date +%F > "$RPS_MARK"
}

migrate_rps_once() {
    [ -f "$RPS_MARK" ] && return 0
    configure_rps
}

# 2.5.42: sshd gives freed memory back. Measured on a live server with ~615 sessions: the heaviest sshd processes held
# 16-39 MB each, all of it in [heap], even with only 10 connections open - a busy moment grows the heap (glibc keeps
# large freed buffers inside it) and it is never returned. Fixed malloc thresholds make big buffers use mmap and trim
# the heap on free. New sshd processes get it; sessions that are open keep running (and slim down when they reconnect).
# Undo: rm /etc/systemd/system/ssh.service.d/rocket-malloc.conf; systemctl daemon-reload
SSHMEM_MARK="${SSHMEM_MARK:-/var/lib/rocket-sshmem-v1}"
configure_sshd_malloc() {
    local unit="" u kill dropin
    for u in ssh sshd; do
        systemctl cat "$u.service" >/dev/null 2>&1 && { unit="$u"; break; }
    done
    [ -n "$unit" ] || return 0
    dropin="/etc/systemd/system/$unit.service.d"
    mkdir -p "$dropin"
    printf '# rocket: sshd returns freed memory to the system\n[Service]\nEnvironment=MALLOC_MMAP_THRESHOLD_=131072\nEnvironment=MALLOC_TRIM_THRESHOLD_=131072\n' > "$dropin/rocket-malloc.conf"
    systemctl daemon-reload
    kill=$(systemctl show "$unit.service" -p KillMode --value 2>/dev/null)
    if [ "$kill" = process ] || [ "$kill" = none ]; then
        # KillMode=process: only the listener is restarted, logged-in sessions stay
        if sshd -t 2>/dev/null; then
            systemctl restart "$unit.service" 2>/dev/null
            systemctl is-active --quiet "$unit.service" || systemctl start "$unit.service" 2>/dev/null
        else
            yellow "sshd config test failed: sshd was not restarted (the memory setting applies at the next restart)"
        fi
    else
        yellow "sshd restart skipped (it would cut sessions); the memory setting applies at the next restart of $unit"
    fi
    mkdir -p "$(dirname "$SSHMEM_MARK")"; date +%F > "$SSHMEM_MARK"
}

migrate_sshmem_once() {
    [ -f "$SSHMEM_MARK" ] && return 0
    configure_sshd_malloc
}

# 2.5.43: BBR congestion control + fq, switched on at INSTALL time (asked for by the admin). An earlier version of this
# installer used cubic (BBR was dropped); the admin measured a clearly better speed with BBR, so it is permanent now:
# set on every fresh install and, once per server, by the update (migrate_bbr_once; a later manual change is kept).
# Undo: rm /etc/sysctl.d/99-bbr.conf /etc/modules-load.d/bbr.conf; sysctl -w net.ipv4.tcp_congestion_control=cubic
configure_bbr() {
    modprobe tcp_bbr 2>/dev/null
    if ! grep -qw bbr /proc/sys/net/ipv4/tcp_available_congestion_control 2>/dev/null; then
        yellow "BBR is not available on this kernel (cubic stays)"
        return 0
    fi
    # an older rocket cubic line (99-ssh-vpn-buffers.conf is read after 99-bbr.conf) would win: remove only that line
    [ -f "$SYSCTL_DIR/99-ssh-vpn-buffers.conf" ] && sed -i -E '/^net\.ipv4\.tcp_congestion_control[[:space:]]*=[[:space:]]*cubic[[:space:]]*$/d' "$SYSCTL_DIR/99-ssh-vpn-buffers.conf"
    mkdir -p "$SYSCTL_DIR"
    printf 'net.core.default_qdisc=fq\nnet.ipv4.tcp_congestion_control=bbr\n' > "$SYSCTL_DIR/99-bbr.conf"
    mkdir -p /etc/modules-load.d
    echo tcp_bbr > /etc/modules-load.d/bbr.conf
    # only this file: a full "sysctl --system" would also re-read sysctl.conf (see configure_net)
    sysctl -p "$SYSCTL_DIR/99-bbr.conf" >/dev/null 2>&1
    green "BBR: $(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null) + $(sysctl -n net.core.default_qdisc 2>/dev/null)"
    mkdir -p "$(dirname "${BBR_MARK:-/var/lib/rocket-bbr-v1}")"; date +%F > "${BBR_MARK:-/var/lib/rocket-bbr-v1}"
}

BBR_MARK="${BBR_MARK:-/var/lib/rocket-bbr-v1}"
migrate_bbr_once() {
    [ -f "$BBR_MARK" ] && return 0
    configure_bbr
}

# udpgw workers (one per core): the script itself writes this marker, also after --remove
LB_MARK="${LB_MARK:-/var/lib/rocket-lb-v2}"
migrate_lb_once() {
    [ -f "$LB_MARK" ] && return 0
    [ -x /usr/local/sbin/rocket-udpgw-lb ] && [ -f /etc/systemd/system/videocall.service ] || return 0
    /usr/local/sbin/rocket-udpgw-lb || yellow "udpgw workers were not set up (single udpgw keeps working)"
}

# panel update: once per server (sshd is only reloaded: logged-in users stay, new logins are lighter)
migrate_lite_once() {
    [ -f "$LITE_MARK" ] && return 0
    configure_sshd_lite
}

configure_tuning() {
    # MariaDB: many short panel/cron requests must never hit "Too many connections"
    mkdir -p /etc/mysql/mariadb.conf.d
    cat > /etc/mysql/mariadb.conf.d/99-rocket.cnf <<'EOF'
[mysqld]
max_connections = 500
wait_timeout = 120
interactive_timeout = 120
EOF
    mysql -e "SET GLOBAL max_connections=500; SET GLOBAL wait_timeout=120; SET GLOBAL interactive_timeout=120;" 2>/dev/null

    configure_net
    configure_sshd_tuning
    touch_net_mark

    # watchdog: restart MariaDB / Apache only when they really stopped answering
    local pp; pp=$(env_get PORT_PANEL)
    cat > /usr/local/sbin/rocket-watchdog <<EOF
#!/bin/bash
mysqladmin ping >/dev/null 2>&1 || systemctl restart mariadb
code=\$(curl -s -m 15 -o /dev/null -w "%{http_code}" http://127.0.0.1:${pp:-8081}/login)
case "\$code" in 2*|3*) ;; *) systemctl restart apache2 ;; esac
EOF
    chmod +x /usr/local/sbin/rocket-watchdog
    (crontab -l 2>/dev/null | grep -v rocket-watchdog; echo "*/2 * * * * /usr/local/sbin/rocket-watchdog") | crontab -
}

# ---------------------------------------------------------------- actions
do_install() {
    need_root
    local reinstall=0 au ap sp up pp oldpp curssh
    is_installed && reinstall=1
    echo
    if [ $reinstall -eq 1 ]; then
        yellow "An existing panel was found: users and settings will be kept."
        oldpp=$(env_get PORT_PANEL)
        au=""; ap=""
    else
        green "=== Rocket Panel installation ==="
    fi
    curssh=$(grep -E "^[[:space:]]*Port[[:space:]]+[0-9]+" /etc/ssh/sshd_config | head -1 | awk '{print $2}')
    if [ $reinstall -eq 1 ]; then
        read -r -p "Panel admin username (blank = keep current): " au
        if [ -n "$au" ]; then read -r -p "Panel admin password: " ap; [ -z "$ap" ] && { red "Password required"; return 1; }; fi
    else
        ask au "Panel admin username" "admin"
        while true; do read -r -p "Panel admin password: " ap || exit 1; [ ${#ap} -ge 4 ] && break; red "At least 4 characters"; done
    fi
    [[ "$au" =~ ^[A-Za-z0-9_.-]*$ ]] || { red "Username: letters, digits, _ . - only"; return 1; }
    [[ "$ap" != *"'"* && "$ap" != *'\'* ]] || { red "Password must not contain ' or \\"; return 1; }
    ask_port pp "Panel port" "${oldpp:-8081}"
    ask_port sp "SSH port" "${curssh:-22}"
    ask_port up "UDPGW port" "$(env_get PORT_UDP | grep . || echo 7300)"
    [ "$pp" = "$sp" ] && { red "Panel port and SSH port must differ"; return 1; }
    if [ "$pp" != "$oldpp" ] && port_in_use_by_other "$pp" "apache2"; then red "Port $pp is already used by another program"; return 1; fi

    install_packages
    fetch_code || return 1
    deploy_code
    setup_database "$au" "$ap" "$sp" "$up"
    env_set PORT_SSH "$sp"; env_set PORT_UDP "$up"; env_set PORT_PANEL "$pp"
    install_sshport_helper
    configure_sudoers
    configure_apache "$pp" "$oldpp"
    if port_in_use_by_other "$sp" "sshd"; then
        yellow "Port $sp is already used by another program (stunnel?). sshd is NOT moved there; customers' links use $sp and the panel watches the real sshd port."
    else
        configure_ssh_port "$sp"
    fi
    sync_local_port
    install_udpgw "$up"
    configure_cron "$pp"
    configure_tuning
    configure_bbr                     # BBR + fq at install time
    configure_quic_block
    mkdir -p "$(dirname "$KA_MARK")"; date +%F > "$KA_MARK"
    configure_sshd_lite
    configure_logs
    configure_rps
    configure_sshd_malloc
    # udpgw is single-threaded: one worker per core (ROCKET_NO_LB=1 skips it; undo: rocket-udpgw-lb --remove)
    if [ -z "${ROCKET_NO_LB:-}" ] && [ -x /usr/local/sbin/rocket-udpgw-lb ]; then
        /usr/local/sbin/rocket-udpgw-lb || yellow "udpgw workers were not set up (single udpgw keeps working)"
    fi
    configure_perf
    timedatectl set-timezone Asia/Tehran >/dev/null 2>&1
    rm -rf "$TMP"
    curl -s -m 20 -o /dev/null "http://127.0.0.1:$pp/login"   # lets the panel run its migrations
    local ip; ip=$(curl -s -m 5 -4 ipv4.icanhazip.com)
    echo
    green "Done."
    echo "Panel : http://${ip:-SERVER_IP}:$pp/login"
    [ -n "$au" ] && echo "Login : $au"
    echo "SSH $sp   UDPGW $up"
}

# root helper used by the panel's "SSH port of the server" field: moves sshd, keeps stunnel pointing at it, rolls back on failure
install_sshport_helper() {
    cat > /usr/local/sbin/rocket-sshport <<'EOF'
#!/bin/bash
# rocket-sshport NEW : move sshd to port NEW (and the stunnel "connect" that points at sshd). Checks first, rolls back on failure.
new="$1"
[[ "$new" =~ ^[0-9]+$ ]] && [ "$new" -ge 2 ] && [ "$new" -le 65535 ] || { echo "bad port"; exit 2; }
cfg=/etc/ssh/sshd_config
log() { echo "$(date '+%F %T') $*" >> /var/log/rocket-sshport.log; }
cur=$(ss -ltnp 2>/dev/null | awk '/"sshd"/ {n=split($4,a,":"); print a[n]}' | sort -un | head -1)
[ -n "$cur" ] || cur=$(grep -E '^Port[[:space:]]+[0-9]+' "$cfg" | head -1 | awk '{print $2}')
cur=${cur:-22}
[ "$cur" = "$new" ] && exit 0
if ss -ltn 2>/dev/null | awk -v p=":$new\$" '$4 ~ p' | grep -q .; then log "refused $new: port in use"; echo "port in use"; exit 3; fi
ts=$(date +%s); bak="$cfg.rocket-port.$ts.bak"; cp -a "$cfg" "$bak"
if grep -qE '^Port[[:space:]]+[0-9]+' "$cfg"; then
    sed -i -E "0,/^Port[[:space:]]+[0-9]+/s//Port $new/" "$cfg"
else
    echo "Port $new" >> "$cfg"
fi
sshd -t 2>/dev/null || { cp -f "$bak" "$cfg"; log "sshd -t failed for $new, restored"; echo "sshd config test failed"; exit 4; }
stun=""
for f in /etc/stunnel/*.conf; do
    [ -f "$f" ] && grep -qE "^connect[[:space:]]*=[[:space:]]*127\.0\.0\.1:$cur\$" "$f" && stun="$stun $f"
done
for f in $stun; do cp -a "$f" "$f.rocket-port.$ts.bak"; sed -i -E "s/^(connect[[:space:]]*=[[:space:]]*127\.0\.0\.1:)$cur\$/\1$new/" "$f"; done
apply() {
    systemctl daemon-reload
    if systemctl is-active --quiet ssh.socket; then systemctl restart ssh.socket; else systemctl restart ssh 2>/dev/null || systemctl restart sshd; fi
    [ -n "$stun" ] && systemctl restart stunnel4 2>/dev/null
}
apply
sleep 1
if ss -ltn 2>/dev/null | awk -v p=":$new\$" '$4 ~ p' | grep -q .; then log "sshd moved $cur -> $new${stun:+ (stunnel:$stun)}"; exit 0; fi
cp -f "$bak" "$cfg"; for f in $stun; do cp -f "$f.rocket-port.$ts.bak" "$f"; done
apply
log "sshd did not listen on $new, rolled back to $cur"; echo "rolled back"; exit 5
EOF
    chmod 755 /usr/local/sbin/rocket-sshport
}

# lets the panel's update button run the root updater (only this one command)
ensure_update_sudo() {
    local f=/etc/sudoers.d/rocket-panel-update
    printf 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/rocket-panel --update, /usr/bin/ss, /usr/sbin/ss, /usr/local/sbin/rocket-sshport, /usr/sbin/tc, /sbin/tc\n' > "$f.new"
    chmod 440 "$f.new"
    if visudo -cf "$f.new" >/dev/null 2>&1; then mv -f "$f.new" "$f"; touch /var/lib/rocket-tc-v1; else rm -f "$f.new"; red "could not install the sudo rule for the update button"; fi
}

do_update() { # panel files only
    need_root
    is_installed || { red "Panel is not installed"; echo "UPDATE-FAILED"; return 1; }
    local ver_old; ver_old=$(cat "$PANEL/VERSION" 2>/dev/null)
    fetch_code || { echo "UPDATE-FAILED"; return 1; }
    deploy_code
    install_sshport_helper
    ensure_update_sudo
    sync_local_port
    chown -R www-data:www-data "$PANEL/storage"
    # the web server is reloaded gracefully; sshd is only reloaded (once) when its keepalive values changed: logged-in users stay connected
    local pp; pp=$(env_get PORT_PANEL)
    configure_cron "${pp:-8081}"      # rewrites the cron loop only when it is an older version
    configure_perf                    # opcache / Apache speed settings (graceful reload inside)
    migrate_net_once                  # TCP / sshd tuning, once per server (sshd is only reloaded, sessions stay)
    migrate_bbr_once                  # BBR + fq (permanent: sysctl.d + modules-load), once per server
    migrate_quic_once                 # UDP/443 (QUIC) not forwarded by udpgw, once per server (no restart)
    migrate_ka_once                   # dead sessions are cut after 2 minutes instead of 10 (sshd reload only)
    migrate_lite_once                 # no PAM / logind session per login (sshd reload only)
    migrate_sshmem_once               # sshd returns freed memory (malloc thresholds), once; only the listener restarts
    migrate_rps_once                  # packet processing spread over all cores (RPS/RFS), once
    migrate_logs_once                 # sshd LogLevel FATAL + journal in RAM (100 MB) + auth.log rotation, once
    migrate_lb_once                   # udpgw on every core: workers + iptables spread (no restart of udpgw, once)
    systemctl reload apache2 2>/dev/null
    curl -s -m 20 -o /dev/null "http://127.0.0.1:${pp:-8081}/login"
    echo "version: ${ver_old:-?} -> $(cat "$PANEL/VERSION" 2>/dev/null)"
    rm -rf "$TMP"
    green "UPDATE-FINISHED"
}

do_change_login() {
    need_root
    is_installed || { red "Panel is not installed"; return 1; }
    local au ap
    read -r -p "New panel username: " au
    [[ "$au" =~ ^[A-Za-z0-9_.-]+$ ]] || { red "Username: letters, digits, _ . - only"; return 1; }
    read -r -p "New panel password: " ap
    [ ${#ap} -ge 4 ] || { red "At least 4 characters"; return 1; }
    [[ "$ap" != *"'"* && "$ap" != *'\'* ]] || { red "Password must not contain ' or \\"; return 1; }
    DB_NAME=$(env_get DB_DATABASE)
    set_admin_login "$au" "$ap" && green "Panel login changed. Nothing else was touched."
}

do_uninstall() {
    need_root
    is_installed || { red "Panel is not installed"; return 1; }
    red "This removes the panel files, web config, cron job and sudo rules."
    echo "SSH users already on the server are NOT deleted."
    read -r -p "Type YES to continue: " c
    [ "$c" = "YES" ] || { echo "Cancelled"; return 0; }
    read -r -p "Also delete the panel DATABASE (all accounts, resellers, settings)? type DELETE or leave blank: " d
    local pp; pp=$(env_get PORT_PANEL)
    [ -n "$pp" ] && sed -i "/^Listen $pp\$/d" /etc/apache2/ports.conf 2>/dev/null
    a2dissite rocket-panel >/dev/null 2>&1; rm -f /etc/apache2/sites-available/rocket-panel.conf
    pkill -f "$WEB/cronjob.sh" 2>/dev/null
    (crontab -l 2>/dev/null | grep -v "cronjob.sh") | crontab -
    rm -f "$WEB/cronjob.sh" /tmp/call_url.lock "$SUDOERS"
    if [ "$d" = "DELETE" ]; then
        mysql -e "DROP DATABASE IF EXISTS \`$(env_get DB_DATABASE)\`;"
        mysql -e "DROP USER IF EXISTS '$(env_get DB_USERNAME)'@'localhost';" 2>/dev/null
    fi
    rm -rf "$PANEL" "$WEB/account" "$WEB/bot"
    systemctl reload apache2 2>/dev/null
    green "Panel removed."
}

# ---------------------------------------------------------------- node (a server that only holds SSH accounts for a master panel)
do_node() {
    need_root
    local conf=/etc/rocket-node/config.json cert=/etc/rocket-node/cert.pem key=/etc/rocket-node/key.pem
    local sp up ap apikey fp ip
    mkdir -p /etc/rocket-node /var/lib/rocket-node
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y >/dev/null 2>&1
    apt-get install -y python3 openssl iproute2 curl adduser passwd procps ca-certificates >/dev/null 2>&1
    command -v python3 >/dev/null 2>&1 || { red "python3 could not be installed"; return 1; }
    grep -qx "/usr/sbin/nologin" /etc/shells || echo "/usr/sbin/nologin" >> /etc/shells
    fetch_code || return 1
    [ -f "$SRC/node/rocket_node_agent.py" ] || { red "node agent is missing in the download"; rm -rf "$TMP"; return 1; }

    if [ -f "$conf" ]; then
        sp=$(python3 -c "import json;print(json.load(open('$conf')).get('ssh_public',22))")
        up=$(python3 -c "import json;print(json.load(open('$conf')).get('udp_public',7300))")
        ap=$(python3 -c "import json;print(json.load(open('$conf')).get('port',8444))")
        apikey=$(python3 -c "import json;print(json.load(open('$conf'))['api_key'])")
        yellow "Existing node found: only the agent is updated (key, certificate and ports stay)."
    else
        ask sp "SSH port for customers" 22; valid_port "$sp" || { red "bad port"; return 1; }
        ask up "UDPGW port" 7300; valid_port "$up" || { red "bad port"; return 1; }
        ask ap "Agent (API) port" 8444; valid_port "$ap" || { red "bad port"; return 1; }
        apikey=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
        python3 - "$conf" "$apikey" "$ap" "$sp" "$up" <<'PYEOF'
import json, sys
c, k, ap, sp, up = sys.argv[1:6]
json.dump({"api_key": k, "port": int(ap), "listen": "0.0.0.0", "cert": "/etc/rocket-node/cert.pem",
           "key": "/etc/rocket-node/key.pem", "ssh_public": int(sp), "udp_public": int(up), "sshd_port": int(sp)}, open(c, "w"))
PYEOF
        chmod 600 "$conf"
        configure_ssh_port "$sp"
        install_udpgw "$up"
        configure_net
        configure_sshd_tuning
        touch_net_mark
        configure_bbr
        configure_quic_block
        configure_sshd_lite
        configure_logs
        configure_rps
        configure_sshd_malloc
        timedatectl set-timezone Asia/Tehran >/dev/null 2>&1
    fi
    if [ ! -f "$cert" ] || [ ! -f "$key" ]; then
        openssl req -x509 -newkey rsa:2048 -nodes -keyout "$key" -out "$cert" -days 3650 -subj "/CN=rocket-node" >/dev/null 2>&1
        chmod 600 "$key"
    fi
    install -m 0755 "$SRC/node/rocket_node_agent.py" /usr/local/sbin/rocket-node-agent
    install -m 0755 "$SRC/install.sh" /usr/local/sbin/rocket-node-install
    cat > /etc/systemd/system/rocket-node.service <<'UNIT_END'
[Unit]
Description=Rocket node agent
After=network-online.target ssh.service

[Service]
ExecStart=/usr/bin/python3 -I /usr/local/sbin/rocket-node-agent
Restart=always
RestartSec=3
LimitNOFILE=65535

[Install]
WantedBy=multi-user.target
UNIT_END
    systemctl daemon-reload
    systemctl enable rocket-node >/dev/null 2>&1
    systemctl restart rocket-node
    rm -rf "$TMP"
    sleep 2
    fp=$(openssl x509 -in "$cert" -noout -fingerprint -sha1 | cut -d= -f2 | tr -d ':' | tr 'A-F' 'a-f')
    ip=$(curl -s -m 5 -4 ipv4.icanhazip.com)
    systemctl is-active --quiet rocket-node && green "Node agent is running." || red "Node agent did not start: journalctl -u rocket-node -n 30"
    echo
    echo "Add this node in the master panel (Nodes page):"
    echo "  Agent URL   : https://${ip:-SERVER_IP}:$ap"
    echo "  API key     : $apikey"
    echo "  Fingerprint : $fp"
    echo "  Customer SSH port $sp, UDPGW $up"
    echo "  (open TCP $ap and $sp in the firewall; update later with: rocket-node-install --node)"
}

menu() {
    while true; do
        echo
        green "===== Rocket Panel ====="
        echo "1) Update panel (files only)"
        echo "2) Install"
        echo "3) Change panel username / password"
        echo "4) Uninstall"
        echo "5) Install as a NODE (for a master panel)"
        echo "0) Exit"
        read -r -p "Choose: " c || exit 0
        case "$c" in
            1) do_update ;;
            2) do_install ;;
            3) do_change_login ;;
            4) do_uninstall ;;
            5) do_node ;;
            0) exit 0 ;;
            *) red "Invalid choice" ;;
        esac
    done
}

case "$1" in
    --update) do_update ;;
    --node) do_node ;;
    "") menu ;;
    *) echo "usage: $0 [--update | --node]"; exit 1 ;;
esac
