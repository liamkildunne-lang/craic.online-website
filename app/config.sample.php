<?php
// Copy this file to app/config.php on the server and fill in the real values.
// config.php is git-ignored, so passwords never end up in the repository.
return [
    // The site's public address, used in links inside emails.
    'base_url' => 'https://craic.online',

    // SQLite database file. It lives outside the web root so nobody can download it.
    'db_path' => __DIR__ . '/../data/craic.sqlite',

    // Craic nights run 6am to 6am in this time zone.
    'timezone' => 'Europe/London',

    // Outgoing email (sign-up confirmations and password resets) goes out as noreply@craic.online.
    // Namecheap Private Email: mail.privateemail.com, port 465, 'ssl', the mailbox's full address and password.
    // (Hostinger Email would be smtp.hostinger.com, port 465.) Easiest way to set this: deploy/set-mail.sh
    'mail' => [
        'from_email' => 'noreply@craic.online',
        'from_name'  => 'Craic Online',
        'reply_to'   => 'support@craic.online',
        'smtp_host'  => 'mail.privateemail.com',
        'smtp_port'  => 465,
        'smtp_secure'=> 'ssl',            // 'ssl' (port 465) or 'tls' (STARTTLS, port 587)
        'smtp_user'  => 'noreply@craic.online',
        'smtp_pass'  => 'CHANGE-ME',
        // While testing you can set this to true: emails are written to data/mail.log instead of sent.
        'log_only'   => false,
    ],

    // Admin accounts: they can set any pub's main photo and remove any photo or listing.
    // An account only becomes admin once its owner has clicked a link emailed to that address.
    'admin_emails' => ['support@craic.online'],

    // Where the contact form's messages go.
    'support_email' => 'support@craic.online',
];
