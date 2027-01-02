# craic.online

The website for Craic Online:

- **Home page**: showcases the apps, with a contact form that goes to support@craic.online.
- **Craic Track** (`/track/`): the web version of the Irish pub app (formerly "Craic Finder"). It has a map of the pubs, search, "% of Lily's" scores, a live Craic Bar shared by everyone (resets at 6am), ratings with comments, visit logging and "My pubs".
- **Accounts** (`/account/`): sign up with email and password, confirm by email, and reset a forgotten password. Emails are sent from noreply@craic.online.
- **Craic GAA 27** (`/craic-gaa-27/`): a coming-soon page with screenshots from the game and an over-18s age check.
- **Privacy** (`/privacy/`).

## How it's built
- Plain HTML, CSS and JavaScript. There's no build step: what's in `public/` is what gets served.
- A small PHP API (`public/api/index.php`) stores data in SQLite (`data/craic.sqlite`, created automatically).
- Email goes out over SMTP using a built-in client in `app/mailer.php`. Settings are in `app/config.php`, copied from `config.sample.php` and git-ignored.
- The map is Leaflet (in `public/vendor/`) with OpenStreetMap tiles.
- The pub list (`public/track/pubs.json`) is copied from the `irish-pub` app's `src/data/pubs.json`. The pubs with ids starting `ov` in England, Scotland and Wales were added here in January 2027 and aren't in the app's list, so keep them when copying in a newer one.
- `public/track/uk-counties.json` has the county borders of England, Scotland and Wales (Boundary-Line and ONS, Open Government Licence), smoothed to about 700 m. `public/js/areas.js` uses them to say which county a pub is in.
- `public/track/towns.json` lists the towns and villages of Ireland and the UK by county (Overture Maps divisions, from OpenStreetMap, ODbL), so typing a town in the area box finds its county.
- Admins change, add and delete pubs on **Admin → Pubs**. Those changes are kept in the database (`pub_changes`) and laid over `pubs.json`, by `app/pubs.php` on the server and `public/js/pubs.js` in the browser, so copying in a newer file doesn't lose them.
- **Postcard shop** (`/postcards/`): sells the seven postcards as a set through Stripe Checkout (`app/postcards.php`). Price, postage, stock, opening and orders are on `/setup-postcards/` (admins only).
- The postcard pictures are in `public/img/postcards/`; `public/track/postcards.json` says which pub each one belongs to.

```
app/          PHP code, config and database schema (not web-visible)
data/         SQLite database and mail log (not in git, not web-visible)
deploy/       nginx config, server setup and update scripts
public/       the website (web root)
```

Setup on the Hostinger VPS: see **[DEPLOY.md](DEPLOY.md)**.
