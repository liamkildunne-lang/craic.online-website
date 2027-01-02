#!/usr/bin/env bash
# One-time setup of a fresh Hostinger VPS (Ubuntu 24.04) for craic.online.
# Run as root from the cloned repo:   bash /var/www/craic.online/deploy/setup.sh
# Safe to run again: each step checks what's already done.
set -euo pipefail

SITE=/var/www/craic.online
DOMAIN=craic.online
EMAIL=support@craic.online
QUICK=${1:-}   # --quick: skip installing packages (used by autoupdate.sh)

if [ "$(id -u)" -ne 0 ]; then echo "Run this as root (or with sudo)."; exit 1; fi
if [ ! -f "$SITE/public/index.html" ]; then echo "Clone the repo to $SITE first (see DEPLOY.md)."; exit 1; fi

PKGS="nginx php8.3-fpm php8.3-sqlite3 php8.3-mbstring php8.3-cli php8.3-gd php8.3-curl php8.3-xml certbot python3-certbot-nginx ufw git unattended-upgrades fail2ban sqlite3 curl"
export DEBIAN_FRONTEND=noninteractive
PHP_RESTART=
if [ "$QUICK" != "--quick" ]; then
  echo "==> Installing nginx, PHP, HTTPS tools and the firewall"
  apt-get update -y
  apt-get install -y $PKGS
  PHP_RESTART=1

  echo "==> Firewall: allow SSH and web only"
  ufw allow OpenSSH >/dev/null
  ufw allow 'Nginx Full' >/dev/null
  ufw --force enable

  echo "==> Automatic security updates"
  dpkg-reconfigure -f noninteractive unattended-upgrades || true
  systemctl enable --now fail2ban
else
  # an update may need packages that weren't on the original list
  MISSING=$(for p in $PKGS; do dpkg -s "$p" >/dev/null 2>&1 || echo "$p"; done)
  if [ -n "$MISSING" ]; then
    echo "==> Installing $MISSING"
    apt-get update -y && apt-get install -y $MISSING && PHP_RESTART=1
  fi
fi

echo "==> Site files and database folder"
git config --global --add safe.directory "$SITE" || true
mkdir -p "$SITE/data"
chown -R www-data:www-data "$SITE/data"
chmod 770 "$SITE/data"
if [ ! -f "$SITE/app/config.php" ]; then
  cp "$SITE/app/config.sample.php" "$SITE/app/config.php"
  echo "    Created app/config.php: put the noreply@craic.online mailbox password in it (see DEPLOY.md)."
fi
chown root:www-data "$SITE/app/config.php"
chmod 640 "$SITE/app/config.php"

echo "==> nginx"
# keep the working file so a bad change can't leave nginx unable to start after a reboot
[ -f /etc/nginx/sites-available/$DOMAIN ] && cp -f /etc/nginx/sites-available/$DOMAIN /etc/nginx/$DOMAIN.last-good
cp "$SITE/deploy/nginx.conf" /etc/nginx/sites-available/$DOMAIN
ln -sf /etc/nginx/sites-available/$DOMAIN /etc/nginx/sites-enabled/$DOMAIN
rm -f /etc/nginx/sites-enabled/default
if ! nginx -t; then
  echo "!! new nginx settings failed the check, putting the last working ones back"
  [ -f /etc/nginx/$DOMAIN.last-good ] && cp -f /etc/nginx/$DOMAIN.last-good /etc/nginx/sites-available/$DOMAIN
  exit 1
fi
systemctl enable --now php8.3-fpm nginx
if [ -n "$PHP_RESTART" ]; then systemctl restart php8.3-fpm; else systemctl reload php8.3-fpm; fi
systemctl reload nginx

echo "==> HTTPS certificate (free, from Let's Encrypt)"
if [ -d /etc/letsencrypt/live/$DOMAIN ]; then
  # put the HTTPS settings back into the freshly copied nginx file
  certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect --agree-tos -m $EMAIL -n --keep-until-expiring || true
elif [ "$QUICK" != "--quick" ]; then
  if certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect --agree-tos -m $EMAIL -n; then
    echo "    HTTPS is on."
  else
    echo "    The certificate will be fetched automatically once craic.online points at this server."
  fi
fi

echo "==> Auto-update from GitHub every 5 minutes, gig dates once a day, queued emails every minute"
cat > /etc/cron.d/craic-online <<CRON
*/5 * * * * root $SITE/deploy/autoupdate.sh >> /var/log/craic-autoupdate.log 2>&1
*/10 * * * * www-data php $SITE/deploy/fetch-tours.php --if-due > /dev/null 2>&1
* * * * * www-data php $SITE/deploy/send-emails.php > /dev/null 2>&1
5-59/10 * * * * www-data php $SITE/deploy/find-sessions.php > /dev/null 2>&1
CRON
chmod 644 /etc/cron.d/craic-online
# The one-off Europe pub download is finished: clear away what it left behind.
rm -rf "$SITE/public/osm-export" "$SITE/data/europe-osm"

[ "$QUICK" = "--quick" ] && exit 0
IP=$(curl -s -4 https://ifconfig.me || hostname -I | awk '{print $1}')
echo
echo "All done. This server's IP address is: $IP"
echo "Open https://$DOMAIN in your browser."
echo "To send emails, edit the mail password:  nano $SITE/app/config.php"
