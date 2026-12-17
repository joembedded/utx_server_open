#!/bin/sh
# Run as root on the installation tree, including existing payloads.
set -eu
cd "${1:?UTX installation directory required}"
test -f sw/Protocol.php
test -f user/sw/user_hook.php
test -d user/data
if [ -n "$(find user \( -type l -o \( -type f -links +1 \) \) -print -quit)" ]; then
    echo "Unexpected link under user/; check before changing permissions." >&2
    exit 1
fi
# Leave the server tree alone. Only data is writable by the shared group.
find user -exec chgrp www-data {} +
chmod 0755 user
find user -maxdepth 1 -type f -exec chmod 0644 {} +
find user/sw -type d -exec chmod 0755 {} +
find user/sw -type f ! -name local.php -exec chmod 0644 {} +
if [ -f user/sw/local.php ]; then chmod 0640 user/sw/local.php; fi
find user/data -type d -exec chmod 2775 {} +
find user/data -type f -exec chmod 0664 {} +
