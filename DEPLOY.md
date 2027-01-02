# Putting craic.online live on the Hostinger VPS

## How it's set up now
- The VPS (Ubuntu 24.04, IP **72.61.206.212**) was reinstalled through the Hostinger API with a **post-install script**. On first boot it cloned this repo to `/var/www/craic.online` and ran `deploy/setup.sh`. The script's output is in `/post_install.log` on the server.
- Every 5 minutes `deploy/autoupdate.sh` pulls new commits from GitHub and puts them live. **To update the site, push to the repo's default branch.**
- The same job fetches the free HTTPS certificate as soon as craic.online and www.craic.online point at the server.
- The domain is registered at **Namecheap**, so its DNS is set there: Advanced DNS → A Record `@` → 72.61.206.212 and A Record `www` → 72.61.206.212. Remove the parking-page records.
- Email isn't set up yet. Until it is, sign-ups don't need confirming, password reset is switched off, and contact-form messages are saved in the database (`messages` table). See step 6 below.

The steps below are the manual way to do the same thing, e.g. on a new server.

You can do all of this from your phone using hPanel and its **Browser terminal**. It takes about 30 minutes, plus some waiting for DNS.

Commands are in grey boxes. Copy each one, paste it into the terminal and press Enter.

---

## 0. Set up the VPS
In hPanel → **VPS** → set up your server:
- **Plain OS → Ubuntu 24.04 LTS**
- Pick a strong **root password** and save it somewhere safe.
- No control panel, no Docker.

When it's ready, the VPS overview page shows its **IP address** (four numbers like `82.25.xx.xx`). You'll need it in the next step.

## 1. Point craic.online at the server (DNS)
Wherever the domain's DNS is managed (for craic.online that's Namecheap → Domain List → Manage → **Advanced DNS**):

| Type | Name | Points to | TTL |
|---|---|---|---|
| A | `@` | your VPS IP | 3600 |
| A | `www` | your VPS IP | 3600 |

Delete any other **A**, **CNAME** or **URL Redirect** records for `@` and `www` (registrars add parking-page ones). **Don't touch the MX, TXT or CNAME records**: email needs them.

DNS changes take anywhere from a few minutes to a couple of hours.

## 2. Open the terminal
hPanel → **VPS** → your server → **Browser terminal** (top right). Log in as `root` with your root password.

## 3. Give the server read access to the GitHub repo
The repo is private, so the server needs its own key.

```
ssh-keygen -t ed25519 -N "" -f /root/.ssh/craic_deploy -C craic-vps && cat /root/.ssh/craic_deploy.pub
```

Copy the line it prints (it starts with `ssh-ed25519`). Then on GitHub:
**liamkildunne-lang/craic.online-website → Settings → Deploy keys → Add deploy key**
- Title: `Hostinger VPS`
- Key: paste the line
- Leave **Allow write access** off
- **Add key**

## 4. Download the site onto the server
```
apt-get update && apt-get install -y git && GIT_SSH_COMMAND="ssh -i /root/.ssh/craic_deploy -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new" git clone git@github.com:liamkildunne-lang/craic.online-website.git /var/www/craic.online
```

## 5. Run the setup script
```
bash /var/www/craic.online/deploy/setup.sh
```
This installs the web server (nginx), PHP, a firewall, automatic security updates and a free HTTPS certificate. If it says the certificate failed, DNS hasn't caught up yet. Wait a bit and run the same command again.

Then open **https://craic.online** 🎉

---

## 6. Email: support@ and noreply@

**craic.online uses Namecheap Private Email.** To connect the site, create the mailbox noreply@craic.online in Namecheap. Then open hPanel → VPS → **Browser terminal** and run:
```
bash /var/www/craic.online/deploy/set-mail.sh
```
Press Enter twice to accept the defaults, then type the noreply@ password (it stays hidden). The script sends a test email to support@.

### Other providers (reference)
A VPS doesn't come with mailboxes, so email is set up separately. The site needs two addresses:

- **support@craic.online**: a real inbox you read. The contact form sends here, and replies to site emails land here.
- **noreply@craic.online**: the site sends sign-up confirmations and password resets from this one.

### Easiest: Hostinger Email
1. hPanel → **Emails**. If your domain came with a free email offer, it shows here. If not, buy the cheapest **Hostinger Email** plan for craic.online.
2. Choose craic.online. Because the domain is at Hostinger, it sets up the DNS (MX, SPF, DKIM) for you. Say yes when it offers.
3. Create the mailbox **support@craic.online**.
4. Create a second mailbox, **noreply@craic.online**, with a long random password. If your plan only allows one mailbox, make noreply@ the mailbox and add support@ as an **alias** or **forwarder** to your own email instead.
5. Put the noreply password into the site's settings. In the Browser terminal:
   ```
   nano /var/www/craic.online/app/config.php
   ```
   Change `'smtp_pass' => 'CHANGE-ME'` to your noreply@ password (keep the quotes). Save with **Ctrl+O**, Enter, then exit with **Ctrl+X**. The other mail settings (`smtp.hostinger.com`, port `465`) are already correct for Hostinger Email.
6. Test it: create an account on https://craic.online/account/ with your own email. The confirmation email should arrive within a minute. If it doesn't, see what went wrong:
   ```
   cat /var/www/craic.online/data/mail.log
   ```

Read your support@ mail at **mail.hostinger.com** or add it to the Gmail / Outlook app on your phone (hPanel → Emails → **Connect apps & devices** gives the settings).

### If you use a different email provider later
Change the `smtp_host`, `smtp_port`, `smtp_secure` (`ssl` for port 465, `tls` for 587), `smtp_user` and `smtp_pass` values in `app/config.php`. Nothing else needs changing.

---

## Updating the site later
When there are new changes on GitHub:
```
bash /var/www/craic.online/deploy/update.sh
```

## Backups
Everything people add (accounts, ratings, visits) is in one file: `/var/www/craic.online/data/craic.sqlite`. Turn on **weekly backups** for the VPS in hPanel, or copy the file somewhere now and then:
```
sqlite3 /var/www/craic.online/data/craic.sqlite ".backup /root/craic-backup-$(date +%F).sqlite"
```

## Trying it on a computer first (optional)
```
cp app/config.sample.php app/config.php     # set 'log_only' => true so emails go to data/mail.log
php -S localhost:8080 -t public deploy/dev-router.php
```
Then open http://localhost:8080.

## Craic Track app: the "update available" pop-up

The phone app (irish-pub repo, version 0.4.0 and later) reads `public/app-version.json` each time it opens.
If the app is older than `latest`, it shows an "Update available" pop-up with a button to the store.

When a new version is live in the store:

1. Change `latest` to that version (the `version` in the app's `app.json`), and push. The site picks it up within 5 minutes.
2. Optional: change `message` to say what's new, e.g. "Live music listings and pub photos are here."
3. Only for a version older apps can't work with: set `minimum` to it. Apps below `minimum` get a pop-up with no "Not now".

"Not now" hides the pop-up for 3 days. `ios` is `null` until the app is on the App Store: put its App Store link there and iPhones get the pop-up too.
Only update `latest` once the new version is actually downloadable, or people get sent to a store page that still has the old one.

## Gigs: "Irish acts on tour"
Craic Track's Live music tab (and the app's Gigs tab) lists UK and Ireland gigs for the Irish music acts in `app/irish-acts.json`, each with links to buy tickets and the nearest Irish pub to the venue. Dates come from Ticketmaster and Skiddle; a gig on both shows both links.

- **Turn it on:** sign in to craic.online as support@, open **craic.online/setup-gigs/** and paste either key or both: Ticketmaster (free at developer.ticketmaster.com, My Apps, the "Consumer Key") and Skiddle (free at skiddle.com/api/join.php, emailed to you). Each key is checked with its site and kept only on the server (`data/ticketmaster.json`, `data/skiddle.json`).
- **Refreshing:** cron runs `deploy/fetch-tours.php --if-due` every 10 minutes; it does the real work once a day, or within 10 minutes after the key is saved or "Refresh gigs now" is pressed. About 230 calls to each site a run (Ticketmaster's free limit is 5,000 a day).
- **Which acts:** Irish music only (trad, folk, ballads, Irish rock, country & Irish, Celtic punk, dance shows), not every act from Ireland. Add or remove lines in `app/irish-acts.json`. If the wrong artist is picked, pin the right one with `"tm": "<Ticketmaster attraction id>"` or `"skiddle": "<Skiddle artist id>"`. The setup page lists acts neither site has.
- **From the bands' own websites:** no key needed. Once a day the same job looks up each act's official website on Wikidata, finds its tour page, and reads the UK and Ireland dates off it (`app/tourpages.php`; saved in `data/tour-pages.json`). Only dates it's sure of go up: full date, and a venue in a UK or Irish town we know. **/setup-gigs/** shows what was found, lets you check the unsure ones, and takes a page's address, or the dates copied from it, for a band the search missed. Pages whose dates load in a Bandsintown or Songkick box, or that turn other websites away, can't be read.
- **Putting a wrong link right:** on /setup-gigs/, "Wrong website?" swaps a band's website for the right one (it's read and checked first). For one gig, sign in as support@, find it on Craic Track's Live music tab and press "Wrong link?": the new page is opened and checked for that band and date, or the gig can be taken off. These are kept in `data/tour-fixes.json` by band, date and town, so they survive the nightly refresh, and can be undone on /setup-gigs/.
- **Links that open the show:** a band's page often links to a venue's front page or a list of every date. `app/giglinks.php` swaps those for the show's own page, from `app/gig-links.json` (found and checked by hand) or from its own nightly search (`data/tour-links.json`), which only uses a page with the band and the date on it. Any left over are listed on /setup-gigs/ under "Ticket links".
- **Searching by place:** the Where box lists the UK's major cities and all 32 Irish counties (`app/places.php`). A gig counts for a city within about 11 to 26 km of its centre.
- Cancelled gigs, add-ons (parking, VIP packages) and gigs outside the UK and Ireland are left out.

### The music page, musicians, favourites and trad sessions
The music is its own part of the site, **Craic Live**, at `/live/` (`public/live/`; the gig cards and the add form are in `public/js/gigs.js`, shared with Craic Track's pub pages). Its first page is one list by date (`public/live/music.js`, from `GET /api/music`): tour gigs, music in the pubs and weekly music nights. **Live trad** (`?view=trad`) and **Live music** (`?view=music`) show the pubs first, then the bands on tour. It opens on this month, and remembers the place you picked. Each band has a page at `/band/the-high-kings`. Old `/track/?tab=music` addresses are sent on to Craic Live (`seo_page()` in `app/seo.php`). Quizzes, one-off events and the match stay on Craic Track (`/track/?tab=weekly`, `?tab=pubs`, `?tab=match`). The card pictures are our own, in `public/img/music/`, one for each style.
- **Musicians** (`/live/?view=bands`): everyone on the acts list, with a blurb, tour page and Spotify link. The blurbs are in `app/act-info.json`, written by us, with facts checked on Wikipedia and the acts' own sites (Spotify doesn't give out its biographies). Change one, or write one for a new band, on **/setup-gigs/ → Bands we look for**; those are kept in `data/act-info.json`.
- **Favourites** (`/live/?view=favourites`): signed-in people tap the heart. Ticket alerts are for one area for all of them, or a different one on a band's page. After each nightly gig refresh, each person gets one email with the gigs that are new, or newly on sale, in their area (`follows_tell()` in `app/music.php`). What's already been seen is in `data/tour-seen.json`; the first run only makes a note of everything, and emails nobody.
- **Start times:** the same nightly run opens the show's page for gigs with no time and reads one if it's there (`data/tour-times.json`).
- **Trad sessions:** cron runs `deploy/find-sessions.php` every 10 minutes. It reads UK and Irish pubs' own websites (60 pubs a run, each pub once a month, following robots.txt) for weekly trad sessions. What it finds waits on **/setup-gigs/ → Trad sessions to check**; only the ones the admin adds show on the site. `app/session-finds.json` has the first few, read by hand. Don't use thesession.org's listings: its licence rules out using them with AI.

## Pubs that serve food
A claimed pub says so on `/my-pub/` or its Craic Track page, with food times if it likes, and then only the pub or an admin can change it. Until then, anyone signed in can say. "Serves food" is in the Show filter on the list and map, and it's on the pub's own website too.

## Marketing emails

Written and sent from **/admin/ → Send an email** (admin account only). They go only to people who ticked yes
to emails at sign-up (or later on their account page) **and** have confirmed their email address. Every email
has a one-click unsubscribe link and a `List-Unsubscribe` header.

Emails are queued and sent by cron (`deploy/send-emails.php`, every minute), 4 a minute by default (about 240
an hour) so the mail provider doesn't block the account. To change the rate, set `'campaign_per_minute' => N`
in `app/config.php`. Check your mail provider's hourly sending limit before raising it.

### Which bands are searched

The gigs list only looks for the acts on **/setup-gigs/ → Bands we look for**. Add a band there (use "Look up"
to pick the right artist on Ticketmaster and Skiddle) or take one off. The edited list is kept in
`data/irish-acts.json`; `app/irish-acts.json` is only the starting list, used until the first edit.
