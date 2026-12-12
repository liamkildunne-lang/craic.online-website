#!/usr/bin/env bash
# Runs every 5 minutes from cron (set up by setup.sh):
#  - pulls new versions of the site from GitHub and puts them live
#  - gets the HTTPS certificate as soon as craic.online points at this server
set -uo pipefail
SITE=/var/www/craic.online
DOMAIN=craic.online
cd "$SITE" || exit 1

before=$(git rev-parse HEAD)
if git pull -q --ff-only 2>/dev/null; then
  after=$(git rev-parse HEAD)
  if [ "$before" != "$after" ]; then
    echo "$(date -Is) updated $before -> $after"
    bash "$SITE/deploy/setup.sh" --quick
  fi
fi

# HTTPS: only ask Let's Encrypt once both names point here (failed tries count against a rate limit)
if [ ! -d /etc/letsencrypt/live/$DOMAIN ]; then
  me=$(curl -s -4 -m 10 https://ifconfig.me || true)
  a=$(getent ahostsv4 $DOMAIN | awk 'NR==1{print $1}')
  w=$(getent ahostsv4 www.$DOMAIN | awk 'NR==1{print $1}')
  if [ -n "$me" ] && [ "$a" = "$me" ] && [ "$w" = "$me" ]; then
    echo "$(date -Is) DNS points here, getting the certificate"
    certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect --agree-tos -m support@$DOMAIN -n --keep-until-expiring
  fi
fi
