#!/usr/bin/env bash
# Pull the latest version of the site from GitHub and put it live.
# Run on the server:   bash /var/www/craic.online/deploy/update.sh
set -euo pipefail
cd /var/www/craic.online
GIT_SSH_COMMAND="ssh -i /root/.ssh/craic_deploy -o IdentitiesOnly=yes" git pull --ff-only
systemctl reload php8.3-fpm
echo "Live now: $(git log -1 --format='%h %s')"
echo "(If deploy/nginx.conf changed in this update, also run: bash deploy/setup.sh)"
