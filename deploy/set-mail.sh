#!/usr/bin/env bash
# Connects the site's outgoing email (sign-up confirmations, password resets, pub claims).
# Run on the server:   bash /var/www/craic.online/deploy/set-mail.sh
# It asks for the mailbox password without showing it, saves it in app/config.php
# (never in git), and sends a test email to support@craic.online.
set -euo pipefail
SITE=/var/www/craic.online
CONFIG=$SITE/app/config.php
cd "$SITE"
[ -f "$CONFIG" ] || cp app/config.sample.php "$CONFIG"

echo "Email for craic.online"
read -r -p "Sending mailbox [noreply@craic.online]: " USER_ADDR
USER_ADDR=${USER_ADDR:-noreply@craic.online}
read -r -p "Mail server [mail.privateemail.com]: " HOST
HOST=${HOST:-mail.privateemail.com}
read -r -s -p "Password for $USER_ADDR (hidden as you type): " PASS
echo
[ -n "$PASS" ] || { echo "No password entered, nothing changed."; exit 1; }

# Write the settings with PHP so any character in the password is stored safely.
MAIL_USER="$USER_ADDR" MAIL_HOST="$HOST" MAIL_PASS="$PASS" php -r '
$f = $argv[1];
$c = require $f;
$c["mail"]["from_email"] = getenv("MAIL_USER");
$c["mail"]["smtp_user"]  = getenv("MAIL_USER");
$c["mail"]["smtp_host"]  = getenv("MAIL_HOST");
$c["mail"]["smtp_port"]  = 465;
$c["mail"]["smtp_secure"] = "ssl";
$c["mail"]["smtp_pass"]  = getenv("MAIL_PASS");
$c["mail"]["log_only"]   = false;
file_put_contents($f, "<?php\n// Written by deploy/set-mail.sh\nreturn " . var_export($c, true) . ";\n");
' "$CONFIG"
chown root:www-data "$CONFIG"
chmod 640 "$CONFIG"
# Settings saved earlier from the /setup-mail/ page would override config.php, so drop them.
rm -f "$(dirname "$CONFIG")/../data/mail.json"
unset PASS

echo "Sending a test email to support@craic.online..."
if sudo -u www-data php -r '
require "app/bootstrap.php";
$ok = send_mail(cfg("support_email"), "Craic Online email is working",
  "This is a test from the craic.online server. Sign-up confirmations and password resets will now be sent.",
  email_html("Email is working", "This is a test from the craic.online server. Sign-up confirmations and password resets will now be sent from " . cfg("mail")["from_email"] . ".", "Open craic.online", cfg("base_url")));
exit($ok ? 0 : 1);'; then
  # People who signed up before email worked never got a confirmation link: count them as confirmed.
  sudo -u www-data php -r 'require "app/bootstrap.php"; $n = q("UPDATE users SET verified_at = ? WHERE verified_at IS NULL", [time()])->rowCount(); echo "Marked $n earlier account(s) as confirmed.\n";'
  echo "Done! Check the support@craic.online inbox for the test email."
else
  echo "The test email failed. The reason is in the last line here:"
  tail -n 1 "$SITE/data/mail.log"
  echo "Usually that means the password was wrong: run this again."
fi
