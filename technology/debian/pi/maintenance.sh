# shellcheck shell=bash
# Weekly Home Assistant update + system cleanup
#
# Install:
#   sudo nano /usr/local/bin/maintenance.sh
#   sudo chmod +x /usr/local/bin/maintenance.sh
#   sudo crontab -e
#     0 2 * * 1 /usr/local/bin/maintenance.sh >> /var/log/maintenance.log 2>&1

# Settings
settings_system_user="system_user"

echo "===== $(date '+%F %T %Z') ====="

# --- Home Assistant update ---

if cd /home/${settings_system_user}/homeassistant; then

  # Pull the new container images
  docker compose pull

  # Image IDs the running containers use vs. the image IDs now on disk
  running=$(docker compose ps -q | xargs -r docker inspect --format '{{.Image}}' | sort -u)
  latest=$(docker compose config --images | xargs -r docker image inspect --format '{{.Id}}' | sort -u)

  if [ "${running}" != "${latest}" ]; then
    echo "New version found, restarting..."
    docker compose up -d --remove-orphans
  else
    echo "Home Assistant already up to date, no restart."
  fi

fi


# --- System cleanup ---

# Update package lists, upgrade installed packages, remove unused packages, and clean cache
sudo apt update && sudo apt full-upgrade -y && sudo apt autoremove -y && sudo apt clean

# Refresh all installed snap packages to their latest versions (only if installed)
command -v snap >/dev/null && sudo snap refresh

# Update all installed Flatpak packages and remove unused dependencies (only if installed)
command -v flatpak >/dev/null && flatpak update -y && flatpak uninstall --unused -y

# Journald logs (keep last 7 days)
sudo journalctl --vacuum-time=7d

# pip cache (as your user, not root)
sudo -u ${settings_system_user} python3 -m pip cache purge

# Docker cleanup
docker container prune -f   # stopped containers
docker image prune -f       # dangling images (also cleans up old HA images)
docker network prune -f     # unused networks
docker builder prune -f     # build cache (slower next build)

[ -f /var/run/reboot-required ] && echo "NOTE: reboot required"
echo "===== Done ====="
