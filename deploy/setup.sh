#!/usr/bin/env bash
# One-time setup of a fresh Hostinger VPS (Ubuntu 24.04) for craic.online.
# Run as root from the cloned repo:   bash /var/www/craic.online/deploy/setup.sh
# Safe to run again: each step checks what's already done.
set -euo pipefail

SITE=/var/www/craic.online
DOMAIN=craic.online
EMAIL=support@craic.online

if [ "$(id -u)" -ne 0 ]; then echo "Run this as root (or with sudo)."; exit 1; fi
if [ ! -f "$SITE/public/index.html" ]; then echo "Clone the repo to $SITE first (see DEPLOY.md)."; exit 1; fi

echo "==> Installing nginx, PHP, HTTPS tools and the firewall"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y nginx php8.3-fpm php8.3-sqlite3 php8.3-mbstring php8.3-cli \
  certbot python3-certbot-nginx ufw git unattended-upgrades fail2ban sqlite3

echo "==> Firewall: allow SSH and web only"
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
ufw --force enable

echo "==> Automatic security updates"
dpkg-reconfigure -f noninteractive unattended-upgrades || true
systemctl enable --now fail2ban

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
cp "$SITE/deploy/nginx.conf" /etc/nginx/sites-available/$DOMAIN
ln -sf /etc/nginx/sites-available/$DOMAIN /etc/nginx/sites-enabled/$DOMAIN
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl enable --now php8.3-fpm nginx
systemctl reload nginx

echo "==> HTTPS certificate (free, from Let's Encrypt)"
if certbot --nginx -d $DOMAIN -d www.$DOMAIN --redirect --agree-tos -m $EMAIL -n; then
  echo "    HTTPS is on."
else
  echo
  echo "    !! The certificate failed. Usually that means craic.online doesn't point at this server yet."
  echo "    !! Check the DNS A records (DEPLOY.md step 1), wait 10-30 minutes, then run this script again."
fi

IP=$(curl -s -4 https://ifconfig.me || hostname -I | awk '{print $1}')
echo
echo "All done. This server's IP address is: $IP"
echo "Open https://$DOMAIN in your browser."
echo "To send emails, edit the mail password:  nano $SITE/app/config.php"
