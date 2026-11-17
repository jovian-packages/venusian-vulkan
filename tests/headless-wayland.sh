#!/bin/bash
# Runs a check script inside the application in the current directory (`php computer probe`), under a private
# headless labwc: its own runtime directory, no physical output, no autostart. The desktop session and its
# screen are not touched.
#
#   cd /path/to/app && /path/to/venusian-vulkan/tests/headless-wayland.sh /path/to/check.php
#
# WLR_RENDERER picks the compositor's renderer: pixman (default) composites a window's pixels unchanged.
# PHP picks the binary (default: php).
set -u
[ $# -eq 1 ] || { echo "usage: $0 /path/to/check.php" >&2; exit 2; }
command -v labwc >/dev/null || { echo "needs labwc" >&2; exit 2; }
RT=$(mktemp -d /tmp/headless-wayland.XXXX)
chmod 700 "$RT"
mkdir -p "$RT/config"
export XDG_RUNTIME_DIR="$RT"
unset WAYLAND_DISPLAY DISPLAY
WLR_BACKENDS=headless WLR_LIBINPUT_NO_DEVICES=1 WLR_HEADLESS_OUTPUTS=1 WLR_RENDERER="${WLR_RENDERER:-pixman}" \
    labwc -C "$RT/config" >"$RT/labwc.log" 2>&1 &
LABWC=$!
for _ in $(seq 50); do ls "$RT"/wayland-? >/dev/null 2>&1 && break; sleep 0.1; done
SOCKET=$(ls "$RT"/wayland-? 2>/dev/null | head -1)
if [ -z "$SOCKET" ]; then
    echo "labwc made no Wayland socket:" >&2; tail -15 "$RT/labwc.log" >&2
    kill $LABWC 2>/dev/null; rm -rf "$RT"; exit 2
fi
export WAYLAND_DISPLAY=$(basename "$SOCKET")
QT_QPA_PLATFORM=wayland GDK_BACKEND=wayland timeout 300 "${PHP:-php}" computer probe --execute "require '$1';"
STATUS=$?
kill $LABWC 2>/dev/null
wait $LABWC 2>/dev/null
[ $STATUS -eq 0 ] || tail -15 "$RT/labwc.log" >&2
rm -rf "$RT"
exit $STATUS
