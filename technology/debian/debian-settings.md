# Debian Settings

> [!NOTE]  
> Last update: 2026-12-10

## Keyboard - US International

```sh
# Install fcitx5 - Wayland-native input method (required for XCompose on Wayland/KDE Plasma 6)
sudo apt install -y fcitx5 fcitx5-frontend-qt5
im-config -n fcitx5

# XCompose rules: maps 'c = ç (Windows US International behavior) (https://github.com/raelgc/win_us_intl)
wget https://raw.githubusercontent.com/raelgc/win_us_intl/master/.XCompose

# Restart PC, then open fcitx5-configtool and add: "English (US, intl., with dead keys)"
fcitx5-configtool
```

## System Settings

Configure systemd-journald globally to automatically cap log retention, limit disk space usage, and prevent log flooding:

```sh
sudo nano /etc/systemd/journald.conf
```

```conf
[Journal]
MaxRetentionSec=30day
SystemMaxUse=1G
Compress=yes
RateLimitIntervalSec=30s
RateLimitBurst=10000
Storage=persistent
```

```sh
sudo systemctl restart systemd-journald
```

## Change locale

```sh
# Check Current Locale Settings
locale

# Reconfigure Locales (en_US.UTF-8)
sudo dpkg-reconfigure locales

# Update the Environment Variables
nano ~/.bashrc

# Add or update the following line
# export LANG=en_US.UTF-8
```

## Sleep (Deep Suspend)

Use S3 deep sleep instead of the default s2idle, which drains more battery while suspended:

```sh
# Check available modes (active one is in brackets)
cat /sys/power/mem_sleep

# Test it for the current boot
echo deep | sudo tee /sys/power/mem_sleep
systemctl suspend

# Make it permanent: add mem_sleep_default=deep to the kernel command line
sudo nano /etc/default/grub
# GRUB_CMDLINE_LINUX_DEFAULT="quiet mem_sleep_default=deep"
sudo update-grub
sudo reboot

# Verify after reboot (should show: s2idle [deep])
cat /sys/power/mem_sleep
```

## KDE Plasma

```sh
# Clock Widget (Digital Clock Applet)

## ISO 8601
kwriteconfig6 --file plasma-org.kde.plasma.desktop-appletsrc \
  --group Containments \
  --group 3 \
  --group Applets \
  --group 22 \
  --group Configuration \
  --group Appearance \
  --key dateFormat "isoDate"

## Show seconds
kwriteconfig6 --file plasma-org.kde.plasma.desktop-appletsrc \
  --group Containments \
  --group 3 \
  --group Applets \
  --group 22 \
  --group Configuration \
  --group Appearance \
  --key showSeconds "2"

## 24 hours format
kwriteconfig6 --file plasma-org.kde.plasma.desktop-appletsrc \
  --group Containments \
  --group 3 \
  --group Applets \
  --group 22 \
  --group Configuration \
  --group Appearance \
  --key use24hFormat "true"


# Activate Num Lock
kwriteconfig6 --file kcminputrc --group Keyboard --key NumLock 0

# Restart KDE Plasma
plasmashell --replace &
```

## Fingerprint

```sh
# Check if fingerprint reader is supported
lsusb | grep -i finger

# Install fprintd
sudo apt install -y fprintd libpam-fprintd

# Enroll fingerprint
fprintd-enroll
```
