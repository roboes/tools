# shellcheck shell=bash
## Photo Tools
# Last update: 2026-10-18


# Rename: ExifTool
# Compare duplicates: DupeGuru
# Test for corrupted images: Bad Peggy
# RAW to .jpg: ImageMagick or Canon Digital Photo Professional 4 (File → Batch process... → Output resolution: 72 dpi; Image quality: 10)
# .heic to .jpg: ImageMagick or XnConvert (Settings: Keep original date/time attributes; JPG - JPEG/JFIF with quality 80)


# Start Bash (Unix Shell)
[ -z "$BASH" ] && exec bash


# Install ExifTool
# sudo apt install -y libimage-exiftool-perl

# Install FFmpeg
# sudo apt install -y ffmpeg

# Install iFuse
# sudo apt install -y ifuse

# Install ImageMagick
# sudo apt install -y imagemagick

# Install Inkscape
# sudo apt install -y inkscape


# Import photos from iPhone
mkdir -p ~/iphone ~/Pictures/Staging ~/Pictures/Import

if ifuse ~/iphone; then
    echo "Transferring files from iPhone to Staging..."
    rsync -rlt --info=progress2 --timeout=30 ~/iphone/DCIM/ ~/Pictures/Staging/
    echo ""

    fusermount -u ~/iphone
    echo "Transfer complete! Safely unmounted iPhone."

    echo "Renaming and flattening files locally..."
	exiftool \
		'-FileName<REVIEW ${FileModifyDate}%-c.%e' \
		-if '($FileTypeExtension eq "mov" and defined $ContentIdentifier)' \
		'-FileName<Apple Live Photo ${CreationDate}%+c.%e' \
		'-FileName<Apple Live Photo ${CreationDate}.${SubSecTime}%+c.%e' \
		-execute \
		-if 'not ($FileTypeExtension eq "mov" and defined $ContentIdentifier)' \
		'-FileName<${DateTimeOriginal}%+c.%e' \
		'-FileName<${DateTimeOriginal}.${SubSecTimeOriginal}%+c.%e' \
		-common_args \
		-dateFormat '%Y-%m-%d, %H.%M.%S' \
		-recurse \
		"-Directory=${HOME}/Pictures/Import" \
		~/Pictures/Staging/

    # Remove sidecar files, then empty subfolders
    find ~/Pictures/Staging -type f -iname '*.AAE' -delete
    find ~/Pictures/Staging -mindepth 1 -type d -empty -delete

    # Check what's left
    if [ -z "$(find ~/Pictures/Staging -type f -print -quit)" ]; then
        rm -rf ~/Pictures/Staging
        echo "Done! Staging cleaned."
    else
        echo "Warning: These files remain in ~/Pictures/Staging:"
        find ~/Pictures/Staging -type f
        echo "Check before deleting."
    fi
else
    echo "Failed to mount iPhone. Ensure the screen is unlocked."
fi


## ExifTool
# %e  - extension
# %+c - copy number on collision same


# Settings
if grep -qi microsoft /proc/version; then
    cd "/mnt/c/Users/${USER}/Pictures/Import"
else
    cd "${HOME}/Pictures/Import"
fi


# Check exiftool version
exiftool -ver


# Photos rename - Rename only photos and videos which contain DateTimeOriginal metadata
exiftool \
    -if '($FileTypeExtension eq "mov" and defined $ContentIdentifier)' \
    '-FileName<Apple Live Photo ${CreationDate}%+c.%e' \
    '-FileName<Apple Live Photo ${CreationDate}.${SubSecTime}%+c.%e' \
    -execute \
    -if 'not ($FileTypeExtension eq "mov" and defined $ContentIdentifier)' \
    '-FileName<${DateTimeOriginal}%+c.%e' \
    '-FileName<${DateTimeOriginal}.${SubSecTimeOriginal}%+c.%e' \
    -common_args \
    -dateFormat '%Y-%m-%d, %H.%M.%S' \
    -recurse \
    .


# Photos rename - Rename all photos and videos given available metadata (where FileModifyDate metadata is the least relevant parameter for the file name and DateTimeOriginal the most relevant)
exiftool \
    -if '($FileTypeExtension eq "mov" and defined $ContentIdentifier)' \
    '-FileName<Apple Live Photo ${CreationDate}%+c.%e' \
    '-FileName<Apple Live Photo ${CreationDate}.${SubSecTime}%+c.%e' \
    -execute \
    -if '($FileTypeExtension eq "mov" and not defined $ContentIdentifier)' \
    '-FileName<${MediaCreateDate}%+c.%e' \
    '-FileName<${CreationDate}%+c.%e' \
    '-FileName<${CreationDate}.${SubSecTime}%+c.%e' \
    -execute \
    -if '($FileTypeExtension ne "mov")' \
    '-FileName<${FileModifyDate}%+c.%e' \
    '-FileName<${ModifyDate}%+c.%e' \
    '-FileName<${ModifyDate}.${SubSecTime}%+c.%e' \
    '-FileName<${CreateDate}%+c.%e' \
    '-FileName<${CreateDate}.${SubSecTime}%+c.%e' \
    '-FileName<${FileCreateDate}%+c.%e' \
    '-FileName<${FileCreateDate}.${SubSecTime}%+c.%e' \
    '-FileName<${MediaCreateDate}%+c.%e' \
    '-FileName<${DateTimeOriginal}%+c.%e' \
    '-FileName<${DateTimeOriginal}.${SubSecTimeOriginal}%+c.%e' \
    -common_args \
    -dateFormat '%Y-%m-%d, %H.%M.%S' \
    -recurse \
    .



# Photo metadata tool - ModifyDate to DateTimeOriginal if Model = 'Redmi Note 8 Pro'
# Optional arguments (comments cannot be placed inside a multi-line command):
#   -if '$Model eq "Redmi Note 8 Pro"'
#   '-SubSecTimeOriginal<SubSecModifyDate'
exiftool \
    -if 'not defined $DateTimeOriginal' \
    -overwrite_original \
    '-DateTimeOriginal<FileCreateDate' \
    .



## Tools

# Metadata info
exiftool -s -G .

# Test for metadata
exiftool '-DateTimeOriginal' '-GPSDateTime' '-SubSecModifyDate' '-SubSecTimeOriginal' '-MediaCreateDate' .

# Detect Apple Live Photos
exiftool -ContentIdentifier .

# Manually change DateTimeOriginal
exiftool -overwrite_original '-DateTimeOriginal=2023-05-07, 13.00.00' -dateFormat '%Y-%m-%d, %H.%M.%S' .

# Manually change MediaCreateDate
exiftool -overwrite_original '-MediaCreateDate=2025-09-16, 12.05.10' -dateFormat '%Y-%m-%d, %H.%M.%S' .

# Add time to DateTimeOriginal (1 year, 12 month, 28 days, 14 hours, 54 minutes, 32 seconds)
exiftool -overwrite_original '-DateTimeOriginal+=1:12:28 14:54:32' .

# Rotate video from vertical to horizontal
exiftool -overwrite_original -rotation=0 .

# Rotate video from horizontal to vertical
exiftool -overwrite_original -rotation=90 .

# FileName to Title
exiftool -overwrite_original '-title<${FileName;s/ \([0-9]{1,5}\)(\.[^.]*)$//}' .

# Title to FileName
exiftool '-FileName<${xmp:Title}%+c.%e' .

# FileModifyDate to DateTimeOriginal
exiftool -overwrite_original '-DateTimeOriginal<FileModifyDate' .

# FileName to DateTimeOriginal (including regular expression to remove SubSecTimeOriginal and n incremental FileName)
exiftool \
    -if 'not defined $DateTimeOriginal' \
    -overwrite_original \
    '-DateTimeOriginal<${FileName; s/([0-9]{4}-[0-9]{2}-[0-9]{2}, [0-9]{2}\.[0-9]{2})\.([0-9]+)(_[0-9]+)?(\.[^.]*)$/$1$4/}' \
    '-SubSecTimeOriginal<${FileName; s/([0-9]{4}-[0-9]{2}-[0-9]{2}, [0-9]{2}\.[0-9]{2})\.([0-9]+)(_[0-9]+)?(\.[^.]*)$/$2/}' \
    .

# Delete RAW if .jpg exists
exiftool \
    -directory=trash \
    -srcfile %d%f.cr2 \
    -ext jpg \
    .



## Regular expressions

# Remove double space
exiftool '-FileName<${FileName; s/ / /}' .

# Remove space between FileName and extension
exiftool '-FileName<${FileName; s/ (\.[^.]*)$/$1/}' .

# Remove (
exiftool '-FileName<${FileName; s/\(/$1/}' .

# Remove )
exiftool '-FileName<${FileName; s/\)/$1/}' .

# Replace _ by space
exiftool '-FileName<${FileName; s/_/ /}' .

# Remove SubSec and increment
exiftool '-FileName<${FileName; s/\.[0-9]{1,5}_[0-9]{1,5}(\.[^.]*)$/$1/}' .



# Move photos without DateTimeOriginal
exiftool \
    '-directory=./New Folder' \
    -if '(not $DateTimeOriginal)' \
    -recurse \
    .

# Move photos to Make Model folder
exiftool '-directory<./${Make} ${Model}' .

# Metadata to .csv
exiftool '-Directory' '-FileName' '-Make' '-Model' '-GPSPosition' '-Title' -csv . > './New Folder/File.csv'

# List all Google Photos files
# Metadata information added by Google Photos: ImageUniqueID, GPSVersionID, XMPToolkit, InstanceID
# https://photo.stackexchange.com/questions/101037/how-to-distinguish-images-compressed-by-google-photos-vs-the-original-using-meta
exiftool -if '($XMPToolkit eq "XMP Core 5.5.0") and ($ImageUniqueID)' -FileName -FilePath -ext jpg .

# Move photos-vs-the-original-using-meta
exiftool -if '($XMPToolkit eq "XMP Core 5.5.0") and ($ImageUniqueID)' '-directory<./New Folder' .

exiftool '-XMPToolkit' -csv . > './File.csv'



### Czkawka

## Installation

# Fetch the latest version tag
VERSION=$(curl -fsSL https://api.github.com/repos/qarmin/czkawka/releases/latest | jq -r '.tag_name'); echo "${VERSION}"

# Download the package
curl -fsSL "https://github.com/qarmin/czkawka/releases/download/${VERSION}/linux_czkawka_gui_heif_libraw" -o "/tmp/czkawka-gui"

# Install the package
sudo install "/tmp/czkawka-gui" "/usr/local/bin/czkawka-gui"


## Use

# Similar Images
# - Resize algorithm → Lanczos3
# - Hash size: 16
# - Hash type: Mean



### FFmpeg
# Useful to get CreateDate for .avi and .mpg files

# Metadata info
ffmpeg -i "./Movie.avi" -dump


## Vectors

# Convert .ai to .svg
for file in *.ai; do
    inkscape "$file" --export-filename="${file%.ai}.svg";
done

# Convert .cdr to .svg
for file in *.cdr; do
    inkscape "$file" --export-filename="${file%.eps}.svg";
done

# Convert .eps to .svg
for file in *.eps; do
    inkscape "$file" --export-filename="${file%.eps}.svg";
done

# Convert .pdf to .svg
for file in *.pdf; do
    inkscape "$file" --export-filename="${file%.pdf}.svg";
done

# Convert .svg to .png
for file in *.svg; do
    # inkscape "$file" --export-type=png --export-width=512 --export-filename="${file%.svg}.png";
    inkscape "$file" --export-type=png --export-filename="${file%.svg}.png";
done


## ImageMagick

# Identify ICC profile
# magick identify -verbose -format %[profile:icc] "./001.HEIC"

# Convert RAW (.cr2) to .jpg
magick mogrify -monitor -format jpg -quality 85 -density 72 "./*.CR2"

# Convert .heic to .jpg
magick mogrify -monitor -format jpg "./*.HEIC"

# Convert .pdf to .png
magick mogrify -monitor -density 300 -format png "./*.pdf"

# Reduce image file size (.jpg)
magick mogrify -monitor -resize 50% "./*.jpg"
magick mogrify -monitor -quality 80 -resize 800x "./*.jpg" # Web
magick mogrify -monitor -quality 80 -resize 1920x "./*.jpg" # Web
magick mogrify -monitor -format jpg -quality 80 -resize 800x "./*.HEIC" # Web
magick mogrify -monitor -format jpg -quality 80 -resize 1920x "./*.HEIC" # Web

# Reduce image file size (.png)
magick mogrify -monitor -resize 800x -colors 256 "./*.png" # Web

## Reduce image file size (.png) - if width > height, resize by width; else resize by height
image="image-1.png"

dimensions=$(magick identify -format "%wx%h" "$image")
width=$(echo $dimensions | cut -d'x' -f1)
height=$(echo $dimensions | cut -d'x' -f2)
if [ "$width" -gt "$height" ]; then
    magick mogrify -monitor -resize 400x -colors 256 "$image"
else
    magick mogrify -monitor -resize x440 -colors 256 "$image"
fi


## Resize image by adding border
magick mogrify -monitor -alpha set -bordercolor none -border 100x0 "./*.png"

## Resize the image to fit within the square dimensions and pad the remaining space
image="image-1.png"

width=$(magick identify -format "%w" "$image")
height=$(magick identify -format "%h" "$image")

if [ "$width" -gt "$height" ]; then
    size="$width"
else
    size="$height"
fi

magick convert "$image" -resize ${size}x${size} -gravity center -background white -extent ${size}x${size} "$image"


# Reduce image file dimensions (.svg)
for file in ./*.svg; do
    rsvg-convert --width 22 --height 13 --format svg --output "${file%.svg}_updated.svg" "$file"
done


# Replace all colors except background in .png image with white
magick "./input.png" -fill white -colorize 100 "./output.png"

# Replace a specific color by transparent background
magick mogrify -monitor -fuzz 10% -transparent "#ffffff" "./*.png"

# Replace a specific color by transparent background (alternative)
# magick mogrify -monitor -alpha on -fuzz 5% -fill none -draw "color 0,0 floodfill" "./*.png"

# Replace a specific color by semi-transparent
magick mogrify -monitor -fuzz 10% -fill "rgba(255,255,255,0.5)" -opaque "#ffffff" "./*.png"

# Crop .png keeping only the shapes
magick mogrify -monitor -trim +repage "./*.png"

# Crop .svg keeping only the shapes
for file in ./*.svg; do
    inkscape "$file" --export-area-drawing --export-plain-svg --export-filename="${file%.svg}_cropped.svg"
done

# Enhance image
magick -monitor "./input.png" -auto-gamma "./output.png"



## Other tools

# Download image using curl
curl "https://www.python.org/static/apple-touch-icon-144x144-precomposed.png" > "./precomposed.png"

# Organize files into year-based folders by extracting the first 4 characters
shopt -s nullglob
for f in [0-9][0-9][0-9][0-9]-*; do
  [ -f "$f" ] && d="${f:0:4}" && mkdir -p "$d" && mv "$f" "$d/"
done
