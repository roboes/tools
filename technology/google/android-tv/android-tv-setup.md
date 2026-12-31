# Android TV Setup

> [!NOTE]  
> Last update: 2026-12-27

```sh
# Settings
settings_tv_ip="192.168.178.28"
settings_custom_launcher="com.overdevs.at4k"
settings_stock_launcher="com.google.android.tvlauncher"
```

## Initial connection

```sh
# Connect via ADB over network
adb connect ${settings_tv_ip}:5555

# List connected devices
adb devices
```

## Identifying installed packages

```sh
# List all installed packages
adb shell pm list packages

# List only disabled packages
adb shell pm list packages -d

# Filter by keyword
adb shell pm list packages | grep -i <keyword>
```

## Removing/disabling bloatware

```sh
google_packages=(
  com.google.android.youtube.tvmusic
  com.google.android.videos
  com.google.android.play.games
  com.google.android.katniss
)

xiaomi_packages=(
  com.xiaomi.mimusic2
  com.xiaomi.statistic
  com.xiaomi.floatingframe
  com.xiaomi.mitv.mediaexplorer
  com.xiaomi.android.tvsetup.partnercustomizer
  com.xiaomi.mitv.tvmanager
  com.xm.webcontent
  com.miui.tv.analytics
  com.mitv.gallery
  com.mitv.dream
  com.mitv.tvhome.atv
  com.mitv.tvhome.mitvplus
  com.mitv.tvhome.michannel
  com.mitv.videoplayer
  android.autoinstalls.config.xiaomi.amelie
)

installed_packages=$(adb shell pm list packages | tr -d '\r')
user_packages=$(adb shell pm list packages -3 | tr -d '\r')

for package in "${google_packages[@]}" "${xiaomi_packages[@]}"; do
  if ! echo "$installed_packages" | grep -qxF "package:$package"; then
    echo "ERROR: package not found: $package"
  elif echo "$user_packages" | grep -qxF "package:$package"; then
    echo "Uninstalling $package ..."
    timeout 30 adb shell pm uninstall "$package" </dev/null \
      || echo "ERROR: failed or timed out: $package"
  else
    echo "Disabling preinstalled $package ..."
    timeout 30 adb shell pm disable-user --user 0 "$package" </dev/null \
      || echo "ERROR: failed or timed out: $package"
  fi
done

echo "Disabled packages:"
adb shell pm list packages -d
```

## Animations

```sh
for setting in window_animation_scale transition_animation_scale animator_duration_scale; do
  adb shell settings put global "$setting" 0.5
done
```

## DNS

```sh
# Current values
adb shell settings get global private_dns_mode
adb shell settings get global private_dns_specifier

adb shell settings put global private_dns_specifier dns.adguard-dns.com
adb shell settings put global private_dns_mode hostname
```

## Replace the stock launcher

```sh
adb shell pm disable-user --user 0 ${settings_stock_launcher}
adb shell pm disable-user --user 0 com.google.android.tvrecommendations
adb reboot
```

## Precompile apps

```sh
adb shell cmd package compile -m speed-profile -f -a
```
