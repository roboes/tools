# Home Assistant

> [!NOTE]  
> Last update: 2026-12-20

## Installation

```sh
# Settings
domain="website.com"
domain_root_path="/home/${domain}"
subdomain="homeassistant"
system_user="system_user"
installation_target="pi"
```

```sh
if [ "${installation_target}" = "pi" ]; then
  installation_path="/home/${system_user}"
else
  installation_path="${domain_root_path}/domains/${subdomain}.${domain}"
fi
```

```sh
if [ "${installation_target}" = "vps" ]; then
    # Create subdomain
    virtualmin create-domain --domain ${subdomain}.${domain} --parent ${domain} --dir --logrotate --virtualmin-nginx --virtualmin-awstats

    # List domains
    virtualmin list-domains --name-only
fi
```

```sh
# Create directories
if [ "${installation_target}" = "pi" ]; then
    sudo mkdir -p ${installation_path}/homeassistant
    sudo mkdir -p ${installation_path}/homeassistant/matter-server
    sudo mkdir -p ${installation_path}/homeassistant/mosquitto
    sudo mkdir -p ${installation_path}/homeassistant/mosquitto/config
    sudo mkdir -p ${installation_path}/homeassistant/mosquitto/data
    sudo mkdir -p ${installation_path}/homeassistant/mosquitto/log
    sudo mkdir -p ${installation_path}/homeassistant/frigate
    sudo mkdir -p /mnt/usb_1/frigate
fi

sudo mkdir -p ${installation_path}/homeassistant/config
sudo chown -R ${system_user}:${system_user} ${installation_path}/homeassistant
```

```sh
# Add the system user to the docker group
sudo usermod -aG docker ${system_user}

# Verify the user is in the docker group
groups ${system_user}
```

```sh
# Create docker-compose.yml - https://www.home-assistant.io/installation/alternative/#docker-compose
if [ "${installation_target}" = "vps" ]; then
cat <<EOF > "${installation_path}/homeassistant/docker-compose.yml"
services:
  homeassistant:
    container_name: "homeassistant_${system_user}"
    image: "ghcr.io/home-assistant/home-assistant:stable"
    volumes:
      - "${installation_path}/homeassistant/config:/config"
      - /etc/localtime:/etc/localtime:ro
      - /run/dbus:/run/dbus:ro
    restart: unless-stopped
    ports:
      - "127.0.0.1:8123:8123"
EOF

else
cat <<EOF > "${installation_path}/homeassistant/docker-compose.yml"
services:
  homeassistant:
    container_name: "homeassistant_${system_user}"
    image: "ghcr.io/home-assistant/home-assistant:stable"
    privileged: true
    security_opt:
      - apparmor:unconfined
    volumes:
      - "${installation_path}/homeassistant/config:/config"
      - /etc/localtime:/etc/localtime:ro
      - /run/dbus:/run/dbus:ro
    restart: unless-stopped
    network_mode: host
    depends_on:
      - matter-server
    cap_add:
      - NET_ADMIN
      - NET_RAW

  matter-server:
    container_name: "matter_server_${system_user}"
    image: ghcr.io/home-assistant-libs/python-matter-server:stable
    volumes:
      - "${installation_path}/homeassistant/matter-server:/data"
      - /run/dbus:/run/dbus:ro
    restart: unless-stopped
    network_mode: host

  mosquitto:
    container_name: "mosquitto_${system_user}"
    image: eclipse-mosquitto:latest
    restart: unless-stopped
    network_mode: host
    volumes:
      - "${installation_path}/homeassistant/mosquitto/config:/mosquitto/config"
      - "${installation_path}/homeassistant/mosquitto/data:/mosquitto/data"
      - "${installation_path}/homeassistant/mosquitto/log:/mosquitto/log"

  frigate:
    container_name: "frigate_${system_user}"
    image: ghcr.io/blakeblackshear/frigate:stable
    privileged: true
    restart: unless-stopped
    shm_size: "256mb"
    volumes:
      - "${installation_path}/homeassistant/frigate:/config"
      - /etc/localtime:/etc/localtime:ro
      - /mnt/usb_1/frigate:/media/frigate
      - type: tmpfs
        target: /tmp/cache
        tmpfs:
          size: 500000000
    devices:
      - /dev/video10
      - /dev/video11
      - /dev/video12
    network_mode: host
    environment:
      - FRIGATE_CAMERA_1_NAME=camera_name
      - FRIGATE_CAMERA_1_IP=192.168.178.02
      - FRIGATE_CAMERA_1_USERNAME=camera_username
      - FRIGATE_CAMERA_1_PASSWORD=camera_password
      - FRIGATE_CAMERA_2_NAME=camera_name
      - FRIGATE_CAMERA_2_IP=192.168.178.02
      - FRIGATE_CAMERA_2_USERNAME=camera_username
      - FRIGATE_CAMERA_2_PASSWORD=camera_password
      - FRIGATE_CAMERA_3_NAME=camera_name
      - FRIGATE_CAMERA_3_IP=192.168.178.02
      - FRIGATE_CAMERA_3_USERNAME=camera_username
      - FRIGATE_CAMERA_3_PASSWORD=camera_password

EOF
fi
```

```sh
if [ "${installation_target}" = "vps" ]; then
    # Find Docker network details
    docker network inspect bridge | grep Gateway
    docker network inspect bridge | grep Subnet

    nano "${installation_path}/homeassistant/config/configuration.yaml"
fi
```

```txt
default_config:

http:
  use_x_forwarded_for: true
  trusted_proxies:
    - 127.0.0.1
    - ::1
    - 172.16.0.0/12
```

```sh
cd ${installation_path}/homeassistant
sudo -u ${system_user} docker compose up -d
```

```sh
# Install HACS (Home Assistant Community Store) directly into the running container
docker exec -it "homeassistant_${system_user}" bash -c "wget -O - https://get.hacs.xyz | bash -"

# Restart containers to load HACS components into memory
docker compose down && docker compose up -d --remove-orphans
```

```sh
# Confirm docker is running
docker ps
```

```sh
# Start docker
# sudo docker start "homeassistant_${system_user}"

# Stop docker
# sudo docker stop "homeassistant_${system_user}"

# Restart containers
# docker compose down && docker compose up -d --remove-orphans

# Logs
# sudo docker logs "homeassistant_${system_user}"
# sudo docker compose logs --tail 50
```

### Recordings

```sh
if [ "${installation_target}" = "pi" ]; then
cat <<EOF > "${installation_path}/homeassistant/mosquitto/config/mosquitto.conf"
listener 1883
allow_anonymous true
persistence true
persistence_location /mosquitto/data/
EOF
fi
```

```sh
if [ "${installation_target}" = "pi" ]; then
cat <<EOF > "${installation_path}/homeassistant/frigate/config.yml"
mqtt:
  enabled: true
  host: localhost
  port: 1883

detectors:
  cpu:
    type: cpu
    num_threads: 2

ffmpeg:
  hwaccel_args: preset-rpi-64-h264

detect:
  enabled: true
  width: 640
  height: 360
  fps: 3

objects:
  track:
    - person
    - bird
    - cat
    - dog
    - bicycle
    # - car
    # - motorcycle
  filters:
    person:
      min_score: 0.65
      threshold: 0.75
    dog:
      min_score: 0.5
    bird:
      min_score: 0.5

review:
  alerts:
    labels:
      - person

record:
  enabled: true
  continuous:
    days: 2
  motion:
    days: 14
  alerts:
    retain:
      days: 14
      mode: all
  detections:
    retain:
      days: 10
      mode: all

snapshots:
  enabled: true
  bounding_box: true
  retain:
    default: 14

cameras:
  camera_1:
    enabled: true
    motion:
      threshold: 30
      contour_area: 100
    record:
      enabled: true
    ffmpeg:
      inputs:
        - path: rtsp://{FRIGATE_CAMERA_1_USERNAME}:{FRIGATE_CAMERA_1_PASSWORD}@{FRIGATE_CAMERA_1_IP}/stream1
          roles:
            - record
        - path: rtsp://{FRIGATE_CAMERA_1_USERNAME}:{FRIGATE_CAMERA_1_PASSWORD}@{FRIGATE_CAMERA_1_IP}/stream2
          roles:
            - detect

  camera_2:
    enabled: true
    motion:
      threshold: 30
      contour_area: 100
    record:
      enabled: true
    ffmpeg:
      inputs:
        - path: rtsp://{FRIGATE_CAMERA_2_USERNAME}:{FRIGATE_CAMERA_2_PASSWORD}@{FRIGATE_CAMERA_2_IP}/stream1
          roles:
            - record
        - path: rtsp://{FRIGATE_CAMERA_2_USERNAME}:{FRIGATE_CAMERA_2_PASSWORD}@{FRIGATE_CAMERA_2_IP}/stream2
          roles:
            - detect

  camera_3:
    enabled: false
    motion:
      threshold: 30
      contour_area: 100
    record:
      enabled: true
    ffmpeg:
      inputs:
        - path: rtsp://{FRIGATE_CAMERA_3_USERNAME}:{FRIGATE_CAMERA_3_PASSWORD}@{FRIGATE_CAMERA_3_IP}/stream1
          roles:
            - record
        - path: rtsp://{FRIGATE_CAMERA_3_USERNAME}:{FRIGATE_CAMERA_3_PASSWORD}@{FRIGATE_CAMERA_3_IP}/stream2
          roles:
            - detect

auth:
  reset_admin_password: true

EOF
fi
```

### Backups

Backup to the VPS.

In Raspberry Pi:

```sh
# Settings
settings_pi_system_user="system_user"
settings_vps_user="${settings_pi_system_user}_homeassistant"
settings_vps_ip="10.6.0.1"
settings_vps_backup_path="/backups/homeassistant/${settings_pi_system_user}"
```

```sh
# Create backup script
cat <<EOF > /home/${settings_pi_system_user}/homeassistant/homeassistant-backup.sh
#!/bin/bash

# Settings
SETTINGS_SSH_KEY="/home/${settings_pi_system_user}/.ssh/id_backup"
SETTINGS_SSH_COMMAND="ssh -i \${SETTINGS_SSH_KEY} -o StrictHostKeyChecking=accept-new"
SETTINGS_REMOTE="${settings_vps_user}@${settings_vps_ip}"
SETTINGS_BASE_DESTINY="${settings_vps_backup_path}"

# Define your source/destination pairs
# Format: "local_source:remote_subfolder"
SYNC_PAIRS=(
  "/home/${settings_pi_system_user}/homeassistant/config/backups/:config"
  "/mnt/usb_1/frigate/exports/:frigate/exports"
  "/mnt/usb_1/frigate/clips/:frigate/clips"
)

# Iterate through pairs
for pair in "\${SYNC_PAIRS[@]}"; do
  SOURCE="\${pair%%:*}"
  DESTINY_FOLDER="\${pair#*:}"

  # Create remote directory if it doesn't exist
  \${SETTINGS_SSH_COMMAND} \${SETTINGS_REMOTE} "mkdir -p \${SETTINGS_BASE_DESTINY}/\${DESTINY_FOLDER}"

  # Run rsync
  rsync -az --partial -e "\${SETTINGS_SSH_COMMAND}" \
    --filter="- *.tmp" \
    "\${SOURCE}" \
    "\${SETTINGS_REMOTE}:\${SETTINGS_BASE_DESTINY}/\${DESTINY_FOLDER}/"
done
EOF

# Ensure permissions are correct
chmod +x /home/${settings_pi_system_user}/homeassistant/homeassistant-backup.sh

# Add to crontab - runs every 12 hours (00:00 and 12:00)
(crontab -u ${settings_pi_system_user} -l 2>/dev/null; echo "0 */12 * * * /home/${settings_pi_system_user}/homeassistant/homeassistant-backup.sh >> /home/${settings_pi_system_user}/homeassistant/homeassistant-backup.log 2>&1") | crontab -u ${settings_pi_system_user} -

# Verify
crontab -u ${settings_pi_system_user} -e
```

```sh
# Generate SSH key pair
ssh-keygen -t ed25519 \
  -C "pi-backup" \
  -f /home/${settings_pi_system_user}/.ssh/id_backup \
  -N ""
```

```sh
# Copy the SSH public key
cat /home/${settings_pi_system_user}/.ssh/id_backup.pub
```

In the VPS:

```sh
# Settings
domain="website.com"
subdomain="subdomain"
settings_pi_system_user="system_user"
settings_vps_backup_path="/backups/homeassistant/${settings_pi_system_user}"
```

```sh
# Create the user with a home directory and bash shell
useradd -m -s /bin/bash ${settings_pi_system_user}_homeassistant
```

```sh
# Create .ssh directory
mkdir -p /home/${settings_pi_system_user}_homeassistant/.ssh
nano /home/${settings_pi_system_user}_homeassistant/.ssh/authorized_keys
# Paste the public key here
```

Configure SSH to use key-based authentication by adding "${settings_pi_system_user}\_homeassistant" to the `AllowUsers` directive.

```sh
sudo nano /etc/ssh/sshd_config
```

```txt
PubkeyAuthentication yes
AllowUsers ${settings_pi_system_user}_homeassistant
```

```sh
chmod 700 /home/${settings_pi_system_user}_homeassistant/.ssh
chmod 600 /home/${settings_pi_system_user}_homeassistant/.ssh/authorized_keys
chown -R ${settings_pi_system_user}_homeassistant:${settings_pi_system_user}_homeassistant /home/${settings_pi_system_user}_homeassistant/.ssh
```

```sh
# Create backup directory
mkdir -p ${settings_vps_backup_path}
chown -R ${settings_pi_system_user}_homeassistant:${settings_pi_system_user}_homeassistant ${settings_vps_backup_path}
```

```sh
# Restart SSH
sudo systemctl restart ssh
```

### Home Assistant Community Store (HACS)

- [Tapo: Cameras Control](https://github.com/jurajnyiri/homeassistant-tapo-control).
- [Frigate](https://github.com/blakeblackshear/frigate-hass-integration).

## Firewall

```sh
# Install and enable firewalld on the Raspberry Pi
sudo apt update && sudo apt install -y firewalld
sudo systemctl enable --now firewalld

# Drop unsolicited incoming traffic by default (established/outbound traffic remains allowed)
sudo firewall-cmd --permanent --set-target=DROP

# Allow SSH and Home Assistant from the local LAN
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="192.168.178.0/24" port protocol="tcp" port="22" accept'
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="192.168.178.0/24" port protocol="tcp" port="8123" accept'
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="192.168.178.0/24" port protocol="tcp" port="8971" accept'

# Allow Home Assistant from WireGuard (for VPS Nginx reverse proxy)
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="10.6.0.0/24" port protocol="tcp" port="8123" accept'

# Matter: mDNS discovery (UDP 5353, IPv4 + IPv6)
sudo firewall-cmd --permanent --add-service=mdns

# Matter: IPv6 neighbor discovery and router advertisements
sudo firewall-cmd --permanent --add-protocol=ipv6-icmp

# Matter: UDP traffic from the local LAN (IPv4)
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="192.168.178.0/24" protocol value="udp" accept'

# Matter: UDP traffic from the local LAN (IPv6: link-local and ULA)
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv6" source address="fe80::/10" protocol value="udp" accept'
sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv6" source address="fd00::/8" protocol value="udp" accept'

# Apply rules permanently
sudo firewall-cmd --reload
```

> [!NOTE] The default `DROP` target blocks mDNS, ICMPv6 and Matter UDP traffic, so the Matter rules above are required for Matter devices to stay online.

## Home Assistant remote access

Expose local Home Assistant instance using Nginx and WireGuard.

`Settings` → `System` → `Network` → `HTTP server` → `Reverse proxy`:

- Enable `Trust X-Forwarded-For`.
- `Trusted proxies`: `10.6.0.1/32`.

## Cloudflare Zero Trust

Cloudflare → `Zero Trust`.

### Policies

`Access controls` → `Policies` → `Add a policy`:

- Home Assistant: `Policy name`: `Home Assistant`. `Action`: `Allow`. `Session duration`: `Same as application session duration`. `Policy rules` → `Include`: `Selector is...`: `Emails`.
- ACME Challenge Passthrough: `Policy name`: `ACME Challenge Passthrough`. `Action`: `Bypass`. `Session duration`: `Same as application session duration`. `Policy rules` → `Include`: `Everyone`.

### Applications

`Access controls` → `Applications` → `Create new application` → `Self-hosted and private` → `Public DNS` → `Continue with Self-hosted and private`:

- Home Assistant: `Application name`: `Home Assistant`. `Session Duration`: `1 month`. `Public hostname`: `homeassistant.website.com`. `Access policies`: `Select existing policies`: `Home Assistant`.
  - Additional settings: `Additional settings` → `Cookie settings` → `Same Site Attribute`: `Lax`.
- Home Assistant ACME Challenge Passthrough: `Application name`: `Home Assistant ACME Challenge Passthrough`. `Session Duration`: `24 hours`. `Public hostname`: `homeassistant.website.com/.well-known/acme-challenge/*`. `Access policies`: `Select existing policies`: `ACME Challenge Passthrough`.

### Cloudflare Caching

Cloudflare → Website → `Caching` → `Cache Rules`.

1. Cache Bypass

- `Rule name`: `Cache Bypass - Home Assistant`.
- `If incoming requests match...`: `(starts_with(http.host, "homeassistant."))`
- `Then...`: `Bypass cache`.
- `Browser TTL`: `Respect origin TTL`.
- `Place at`: `Last`.

---

## Nginx Directives

### /etc/nginx/sites-available/homeassistant.website.com.conf

```nginx
server {
    # ...

    # Security Headers
    set $content_security_policy "";
    add_header Content-Security-Policy $content_security_policy always;

    # ...

    ## Main application entry point
    location / {
        proxy_pass http://10.6.0.2:8123;

        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;

        # Increase these values to handle VPN latency
        proxy_connect_timeout 300s;
        proxy_send_timeout 300s;
        proxy_read_timeout 300s;

        proxy_buffering off;
        proxy_request_buffering off;
        proxy_max_temp_file_size 0;
    }

}
```

```sh
# Restart Nginx
nginx -t && systemctl reload nginx
```

In Home Assistant: `Settings` → `System` → `Network` → `Home Assistant URL`.

- Internal URL: `http://192.168.x.x:8123`.
- External URL: `https://homeassistant.website.com`.

## Update

```sh
cd ${installation_path}/homeassistant
```

```sh
# Pull the new container images
docker compose pull

# Restart with the new version
docker compose up -d --remove-orphans
```

```sh
# Clean up old images
docker image prune -f
```

## Blueprints

- [IKEA BILRESA Remote Control](https://community.home-assistant.io/t/ikea-bilresa-scroll-wheel-blueprint-matter-the-original/965365)
