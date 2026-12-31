#!/bin/sh
# Debian/Ubuntu merged-/usr, bubblewrap and FFmpeg. No host checkout or network.
set -eu
umask 077
mode=$1
source=$2
test -f "$source"
case "$mode" in
    probe)
        set -- /usr/bin/ffprobe -protocol_whitelist file -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 /input
        ;;
    proxy)
        output=$3
        test ! -e "$output"
        (set -C; : > "$output")
        set -- --bind "$output" /output.mp4 /usr/bin/ffmpeg -nostdin -v error -protocol_whitelist file -threads 2 -y -i /input -map 0:v:0 -map '0:a?' -vf scale=960:-2:force_original_aspect_ratio=decrease -pix_fmt yuv420p -movflags +faststart -c:v libx264 -threads 2 -preset veryfast -crf 30 -c:a aac -b:a 96k /output.mp4
        ;;
    *) exit 64 ;;
esac
ulimit -t 1800
ulimit -v 2097152
exec /usr/bin/timeout -k 5 1800 /usr/bin/bwrap --unshare-all --new-session --die-with-parent \
    --clearenv --setenv PATH /usr/bin --setenv OPENBLAS_NUM_THREADS 1 --cap-drop ALL \
    --ro-bind /usr /usr --symlink usr/lib /lib --symlink usr/lib64 /lib64 \
    --ro-bind /etc/alternatives /etc/alternatives --ro-bind /etc/ld.so.cache /etc/ld.so.cache \
    --proc /proc --dev /dev --tmpfs /tmp --ro-bind "$source" /input "$@"
