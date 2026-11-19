#!/usr/bin/env bash
# Prepares a fresh Ubuntu 24.04 server for the platform (docs/EXPLOITATION.md), as root:
#
#   bash web/scripts/server-setup.sh
#
# Security updates every night, SSH by key only, a firewall open on 22, 80 and 443,
# Docker with its logs rotated, 4 GB of swap and the backup of the night. A second
# run changes nothing.

set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then
    echo "ERREUR : à lancer en root." >&2
    exit 1
fi
# The key given to Hetzner at the creation of the server: without it, closing the
# passwords would lock everyone out.
if [ ! -s /root/.ssh/authorized_keys ]; then
    echo "ERREUR : aucune clé SSH pour root. Créez le serveur avec votre clé." >&2
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get -y -q upgrade
apt-get -y -q install ca-certificates curl git ufw unattended-upgrades

# Security updates every night; a restart at 4 h when the kernel needs one, and the
# containers start again by themselves (restart: unless-stopped).
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'CONF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
CONF
cat > /etc/apt/apt.conf.d/52agent-formation <<'CONF'
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "04:00";
CONF

# SSH by key only. The first value read wins: this file comes before the others.
cat > /etc/ssh/sshd_config.d/10-agent-formation.conf <<'CONF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
CONF
sshd -t
systemctl try-reload-or-restart ssh

# Only SSH and the web. Docker publishes nothing else (docker-compose.prod.yml).
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow 443/udp
ufw --force enable

# Docker from its own repository (docs.docker.com/engine/install/ubuntu).
if ! command -v docker >/dev/null 2>&1; then
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
        > /etc/apt/sources.list.d/docker.list
    apt-get update -q
    apt-get -y -q install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi

# Logs of the containers: 5 files of 10 MB each at most, never a full disk.
if [ ! -f /etc/docker/daemon.json ]; then
    printf '{"log-driver": "json-file", "log-opts": {"max-size": "10m", "max-file": "5"}}\n' > /etc/docker/daemon.json
    systemctl restart docker
fi

# The UDP buffers HTTP/3 asks for (Caddy warns below 7 MB).
printf 'net.core.rmem_max=7500000\nnet.core.wmem_max=7500000\n' > /etc/sysctl.d/60-agent-formation.conf
sysctl -q --system

# Swap, for the builds of the image and the peaks of ffmpeg.
if [ -z "$(swapon --show --noheadings)" ]; then
    fallocate -l 4G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile >/dev/null
    swapon /swapfile
    echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# The backup of the night (scripts/backup.sh), at 3 h, before the restarts of 4 h.
WEB="$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)"
printf 'MAILTO=""\n0 3 * * * root bash %s/scripts/backup.sh >> /var/log/agent-formation-backup.log 2>&1\n' "$WEB" \
    > /etc/cron.d/agent-formation

echo
echo "Serveur prêt. Suite : docs/EXPLOITATION.md, parties 3 et 4."
