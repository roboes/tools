# shellcheck shell=bash
## Server Backup
# Last update: 2026-10-18


# Start Bash (Unix Shell)
[ -z "${BASH}" ] && exec bash


# Install rsync
# sudo apt install -y rsync


# Settings
settings_vps_host="ssh.website.com"
settings_vps_user="sysadmin"
settings_vps_passphrase="passphrase"
settings_vps_ssh_key="${HOME}/.ssh/id_ed25519_website.com"
settings_vps_cloudflared="/usr/bin/cloudflared"
settings_vps_backup_directory="/backups"
settings_vps_backup_extra_directories=(
  "${settings_vps_backup_directory}/homeassistant"
)
settings_local_backup_directory="${HOME}/Downloads/virtualmin_backups"
settings_files_to_skip=(
  "photos.website.com.tar.gz*"
)
# Pass the passphrase via environment variable (sshpass -e) so it is not visible in the process list
export SSHPASS="${settings_vps_passphrase}"
settings_vps_ssh_command=(
  sshpass -P passphrase -e -v --
  ssh -i "${settings_vps_ssh_key}"
  -o StrictHostKeyChecking=accept-new
  -o "ProxyCommand=${settings_vps_cloudflared} access ssh --hostname ${settings_vps_host}"
)
settings_vps_rsync_e="sshpass -P passphrase -e -v -- ssh -i \"${settings_vps_ssh_key}\" -o StrictHostKeyChecking=accept-new -o \"ProxyCommand=${settings_vps_cloudflared} access ssh --hostname ${settings_vps_host}\""


# Functions

rsync_remote() {
  local exclude_args=()
  for file in "${settings_files_to_skip[@]}"; do
    exclude_args+=(--exclude="${file}")
  done

  rsync -avz \
    -e "${settings_vps_rsync_e}" \
    --rsync-path="sudo rsync" \
    "${exclude_args[@]}" \
    --progress "$@"
}

backup_sync_latest_locally() {
  local latest_remote_backup
  latest_remote_backup=$("${settings_vps_ssh_command[@]}" "${settings_vps_user}@${settings_vps_host}" \
    "ls -1dt ${settings_vps_backup_directory}/backup-* 2>/dev/null | head -n 1")

  if [[ -z "${latest_remote_backup}" ]]; then
    echo "❌ No backup folder found on remote server"
    return 1
  fi
  echo "✅ Newest backup on server: ${latest_remote_backup}"

  mkdir -p "${settings_local_backup_directory}"
  rsync_remote "${settings_vps_user}@${settings_vps_host}:${latest_remote_backup}/" "${settings_local_backup_directory}/"
}

backup_sync_extra_directories() {
  local remote_dir folder_name
  for remote_dir in "${settings_vps_backup_extra_directories[@]}"; do
    folder_name="$(basename "${remote_dir}")"
    echo "📁 Syncing extra directory: ${remote_dir}"

    mkdir -p "${settings_local_backup_directory}/${folder_name}"
    rsync_remote "${settings_vps_user}@${settings_vps_host}:${remote_dir}/" \
      "${settings_local_backup_directory}/${folder_name}/"
  done
}

# Backup
backup_sync_latest_locally || exit 1
backup_sync_extra_directories
